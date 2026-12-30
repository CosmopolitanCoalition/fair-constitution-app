/* ============================================================================
   CGA — registry/surfaces.js

   THE PAGE REGISTRY. Every page address of the app is written here once, and
   nowhere else. The main menu, the Settings list, the node menu, the host
   menu, the screen bar tabs and the workspace tiles are all made from this
   file. The guided tour and the Learn drawer text live here too.

   One row is one page:
     id        the name other code uses for the page
     href      the address. `null` means the page is planned and not built.
     label     the English name. labelKey is its key in the language files
               (when a row gives none it is 'c_navigation.<id>').
     area      the part of the app the page belongs to (see AREAS)
     kit       the node kit the page belongs to (the area gives it unless the
               row names one)
     menus     the menus the page shows in. This is worked out from the menu
               lists below, so a row never names its own menus.
   A row may also carry icon, contract (the mockup it implements), phase,
   roles (the roles that act on the page; a role never hides a page),
   sandbox, public, and sitemap: false (kept out of the full map).

   Rules the pin tests/js/pageRegistry.test.mjs holds:
     - every GET page route in routes/web.php and routes/auth.php has a row here;
     - no two rows share an address;
     - a menu list names pages by id and holds no address of its own.

   A page with a record in its address (/bills/{bill}) has no row. A person
   reaches it from the page that lists those records.

   Keep each row on ONE line with id before href. Two PHP tests read the rows
   as text (tests/Feature/NavRoleGateParityTest.php).
   ============================================================================ */

/* The areas, in the order the full map shows them. Each area names the kit
   its pages belong to. The Community kit owns no page path (NodeKits::PATHS),
   so a community page stays open on every node. */
export const AREAS = [
    /* Lane F1 (the one frame): the home pages of the spaces and Accounts and keys. */
    { key: 'spaces', title: 'Spaces', kit: 'individual', titleKey: 'c_frame.area_spaces' },
    { key: 'workspace', title: 'My workspace', kit: 'individual' },
    { key: 'settings', title: 'Settings', kit: 'individual', titleKey: 'c_personal.prg_area_settings' },
    { key: 'mynode', title: 'My box', kit: 'individual' },
    { key: 'screens', title: 'Screens and broadcasts', kit: 'individual', titleKey: 'c_personal.prg_area_screens' },
    { key: 'rooms', title: 'Rooms & the square', kit: 'community' },
    { key: 'me', title: 'Me & my account', kit: 'individual' },
    { key: 'elections', title: 'A place’s elections', kit: 'community' },
    { key: 'chamber', title: 'A place’s chamber', kit: 'community' },
    { key: 'executive', title: 'A place’s executive', kit: 'community' },
    { key: 'courts', title: 'A place’s courts', kit: 'community' },
    { key: 'organizations', title: 'Organizations', kit: 'organization' },
    { key: 'places', title: 'Places & their processes', kit: 'community' },
    { key: 'market', title: 'Market', kit: 'community' },
    { key: 'help', title: 'Learn & help', kit: 'individual' },
    { key: 'records', title: 'Records & the clock', kit: 'community' },
    { key: 'node', title: 'Run a box', kit: 'individual' },
    { key: 'build-team', title: 'For the build team', kit: 'individual' },
];

/* ------------------------------------------------------------- the pages
   Every page, one row each, grouped by area. */
const PAGE_ROWS = [
    /* ---- Spaces (lane F1, the one frame). The Me home is the workspace home page. */
    { id: 'space-household', label: 'Household home', icon: 'home', href: '/spaces/household', area: 'spaces', labelKey: 'c_frame.pg_hh_home_full' },
    { id: 'space-organizations', label: 'Organizations home', icon: 'building', href: '/spaces/organizations', area: 'spaces', labelKey: 'c_frame.pg_org_home_full' },
    { id: 'space-community', label: 'Community home', icon: 'landmark', href: '/spaces/community', area: 'spaces', labelKey: 'c_frame.pg_civ_home_full' },
    { id: 'space-box', label: 'Box home', icon: 'box', href: '/spaces/box', area: 'spaces', labelKey: 'c_frame.pg_box_home' },
    { id: 'space-box-setup', label: 'Box setup', icon: 'list-checks', href: '/spaces/box/setup', area: 'spaces', labelKey: 'c_frame.pg_box_setup' },
    { id: 'accounts-keys', label: 'Accounts and keys', icon: 'key', href: '/keys', area: 'spaces', labelKey: 'c_frame.pg_keys' },
    /* ---- My workspace */
    { id: 'workspace-home', label: 'Home', icon: 'home', href: '/workspace', area: 'workspace' },
    { id: 'workspace-voice', label: 'Voice', icon: 'message-square', href: '/workspace/voice', area: 'workspace' },
    { id: 'workspace-calendar', label: 'Calendar', icon: 'clock', href: '/workspace/calendar', area: 'workspace' },
    { id: 'workspace-tasks', label: 'Tasks', icon: 'list-checks', href: '/workspace/tasks', area: 'workspace' },
    { id: 'workspace-task-lists', label: 'Task lists', icon: 'list-checks', href: '/workspace/tasks/lists', area: 'workspace', labelKey: 'c_worklist.title' },
    { id: 'workspace-task-import', label: 'Bring in a task list', icon: 'list-checks', href: '/workspace/tasks/import', area: 'workspace', labelKey: 'c_worklist.imp_title' },
    { id: 'workspace-contacts', label: 'Contacts', icon: 'users', href: '/workspace/contacts', area: 'workspace' },
    { id: 'workspace-pipelines', label: 'Workflows', icon: 'list-checks', href: '/workspace/pipelines', area: 'workspace' },
    { id: 'workspace-devices', label: 'Home and TV', icon: 'sliders', href: '/workspace/devices', area: 'workspace' },
    // W-0667: the home cut-over list: each device is moved only after it was seen working on this box.
    { id: 'household-cutover', label: 'Home cut-over list', icon: 'list-checks', href: '/household/cutover', area: 'workspace', labelKey: 'c_zo_sites.hc_title', kit: 'household' },
    { id: 'workspace-texts', label: 'Texts', icon: 'message-square', href: '/workspace/texts', area: 'workspace' },
    { id: 'workspace-messages', label: 'Messages', icon: 'message-square', href: '/messages', area: 'workspace' },
    { id: 'workspace-phone', label: 'Phone', icon: 'phone', href: '/workspace/phone', area: 'workspace' },
    { id: 'workspace-media', label: 'Media', icon: 'film', href: '/workspace/media', area: 'workspace' },
    { id: 'workspace-music', label: 'Music', icon: 'music', href: '/workspace/music', area: 'workspace', labelKey: 'c_personal.mus_title' },
    { id: 'workspace-timers', label: 'Timers and alarms', icon: 'clock', href: '/workspace/timers', area: 'workspace', labelKey: 'c_personal.tmr_title' },
    { id: 'workspace-signatures', label: 'Documents to sign', icon: 'file-text', href: '/signatures', area: 'workspace', labelKey: 'c_personal.sgn_title' },
    // Lanes workout-model (W-0625) and workout-mode (W-0628): the workouts page and workout mode for the TV and the phone.
    { id: 'workspace-workouts', label: 'Workouts', icon: 'list-checks', href: '/workspace/workouts', area: 'workspace', labelKey: 'c_personal.wkm_title' },
    { id: 'workspace-workout-mode', label: 'Workout mode', icon: 'clock', href: '/workspace/workouts/live', area: 'workspace', labelKey: 'c_personal.wkt_title' },
    // Lane media-worker (W-0634): content projects of a person and of their organizations.
    { id: 'workspace-content', label: 'Content projects', icon: 'file-text', href: '/workspace/content', area: 'workspace', labelKey: 'c_personal.mwk_projects_title' },
    // Lane text-translation (W-0637): the glossary of an owner that translation of captions and transcripts uses.
    { id: 'workspace-content-glossary', label: 'Translation glossary', icon: 'file-text', href: '/workspace/content/glossary', area: 'workspace', labelKey: 'c_personal.ttr_glossary_title' },
    { id: 'workspace-content-board', label: 'Content board', icon: 'list-checks', href: '/workspace/content/board', area: 'workspace', labelKey: 'c_personal.cbd_title' },
    { id: 'workspace-posts', label: 'Outside posts', icon: 'list-checks', href: '/workspace/posts', area: 'workspace', labelKey: 'c_personal.opq_title' },
    // W-1114: the social media manager: the archive of own posts from other platforms, the paid ads, and the figures of each post.
    { id: 'workspace-post-archive', label: 'Posts from other places', icon: 'folder', href: '/workspace/post-archive', area: 'workspace', labelKey: 'c_outsocial.ar_title' },
    { id: 'workspace-ads', label: 'Paid ads', icon: 'flag', href: '/workspace/ads', area: 'workspace', labelKey: 'c_outsocial.ads_title' },
    { id: 'workspace-post-figures', label: 'Numbers of your posts', icon: 'bar-chart', href: '/workspace/post-figures', area: 'workspace', labelKey: 'c_outsocial.fig_title' },
    { id: 'workspace-media-details', label: 'Media details', icon: 'film', href: '/workspace/media/details', area: 'workspace', labelKey: 'c_personal.mdt_title' },
    { id: 'workspace-jarvis', label: 'Assistants', icon: 'message-square', href: '/workspace/jarvis', area: 'workspace' },
    { id: 'workspace-questions', label: 'Questions', icon: 'list-checks', href: '/workspace/questions', area: 'workspace' },
    { id: 'workspace-notes', label: 'Notes', icon: 'list-checks', href: '/workspace/notes', area: 'workspace' },
    { id: 'workspace-labels', label: 'Labels, tags and projects', icon: 'list-checks', href: '/labels', area: 'workspace', labelKey: 'c_personal.lbl_title' },
    { id: 'workspace-inbox', label: 'Inbox', icon: 'mail', href: '/workspace/inbox', area: 'workspace' },
    { id: 'workspace-receptionist', label: 'Receptionist', icon: 'users', href: '/workspace/receptionist', area: 'workspace' },
    { id: 'workspace-dashboards', label: 'Dashboards', icon: 'list-checks', href: '/workspace/dashboards', area: 'workspace', labelKey: 'c_personal.dsh_title' },
    { id: 'workspace-routines', label: 'Routines', icon: 'clock', href: '/workspace/routines', area: 'workspace', labelKey: 'c_personal.prg_routines' },
    { id: 'workspace-routine-editor', label: 'Workflow editor', icon: 'clock', href: '/workspace/routines/editor', area: 'workspace', labelKey: 'c_personal.wfe_title' },
    { id: 'workspace-screen-pictures', label: 'Kept screen pictures', icon: 'image', href: '/workspace/screen-pictures', area: 'workspace', labelKey: 'c_personal.prg_screen_pictures' },
    { id: 'posts', label: 'Posts', icon: 'message-square', href: '/posts', area: 'workspace', labelKey: 'c_personal.cpo_nav' },
    { id: 'outside', label: 'People outside the mesh', icon: 'users', href: '/outside', area: 'workspace', labelKey: 'c_personal.olc_nav' },
    /* The page a phone opens when a person shares something to this app. */
    { id: 'share-in', label: 'Shared with this app', icon: 'plus', href: '/share-in', area: 'workspace', labelKey: 'c_personal.prg_share_in', sitemap: false },
    /* ---- Settings */
    { id: 'settings-home', label: 'Settings home', icon: 'gear', href: '/settings', area: 'settings', labelKey: 'c_personal.set_nav_home' },
    /* The settings tab of the profile page. It is the same page as my-record, opened on another tab. */
    { id: 'profile-settings', label: 'Profile', icon: 'user', href: '/civic/record?tab=settings', area: 'settings', labelKey: 'c_personal.set_nav_profile' },
    { id: 'household', label: 'Household', icon: 'home', href: '/household', area: 'settings', labelKey: 'c_personal.set_nav_household', kit: 'household' },
    { id: 'settings-audience', label: 'Who sees what', icon: 'users', href: '/settings/audience', area: 'settings', labelKey: 'c_personal.aur_nav' },
    /* W-0607: the locked area. The notes page links to it. It has no line in the Settings list yet. */
    { id: 'settings-locked-area', label: 'Locked area', icon: 'lock', href: '/settings/locked-area', area: 'settings', labelKey: 'c_personal.lck_title' },
    { id: 'settings-join-approval', label: 'Who may join', icon: 'users', href: '/settings/join-approval', area: 'settings', labelKey: 'c_personal.jap_title' },
    { id: 'settings-mesh-health', label: 'Mesh health', icon: 'globe', href: '/settings/mesh-health', area: 'settings', labelKey: 'c_personal.mhl_nav' },
    { id: 'settings-two-node-check', label: 'Two-node check', icon: 'list-checks', href: '/settings/two-node-check', area: 'settings', labelKey: 'c_personal.tnc_title' },
    // Lanes sites (W-0748) and long-posts (W-0749): the site of an owner and the articles of a writer.
    { id: 'settings-sites', label: 'My site', icon: 'globe', href: '/settings/sites', area: 'settings', labelKey: 'c_personal.sit_nav' },
    // W-1050: the toolkit requests of a site, and how the toolkits are made and sent.
    { id: 'settings-toolkits', label: 'Toolkits', icon: 'list-checks', href: '/settings/toolkits', area: 'settings', labelKey: 'c_personal.tkp_nav' },
    { id: 'settings-articles', label: 'Articles', icon: 'file-text', href: '/settings/articles', area: 'settings', labelKey: 'c_personal.lpo_title' },
    { id: 'settings-relationships', label: 'Relationships', icon: 'users', href: '/settings/relationships', area: 'settings', labelKey: 'c_personal.rrl_tie_nav' },
    { id: 'settings-voice-print', label: 'Your voice', icon: 'users', href: '/settings/voice-print', area: 'settings', labelKey: 'c_personal.pas_print_title' },
    { id: 'settings-tools', label: 'Assistant tools', icon: 'list-checks', href: '/settings/tools', area: 'settings', labelKey: 'c_personal.set_nav_tools' },
    { id: 'settings-memory', label: 'Memory', icon: 'file-text', href: '/settings/memory', area: 'settings', labelKey: 'c_personal.set_nav_memory' },
    { id: 'workspace-security', label: 'Sign-in security', icon: 'lock', href: '/connections/security', area: 'settings' },
    { id: 'workspace-services', label: 'Connected services', icon: 'gear', href: '/connections/services', area: 'settings' },
    // Work row W-1108: every outside service with a guide, with what is connected, put off and refused.
    { id: 'settings-connection-offer', label: 'Connections to offer', icon: 'link', href: '/connections/offer', area: 'settings', labelKey: 'c_connlist.title' },
    // W-1118: a person links an own WhatsApp, Signal or Telegram account or an own Discord bot.
    { id: 'settings-outside-chats', label: 'Outside chats', icon: 'message-square', href: '/connections/chats', area: 'settings', labelKey: 'c_personal.clk_title' },
    // Lane pay-connections (W-0750): payment handles, the owner's own payment provider, pay buttons and reports.
    { id: 'workspace-payments', label: 'Payments', icon: 'globe', href: '/connections/payments', area: 'settings', labelKey: 'c_personal.pay_title' },
    { id: 'workspace-outside-money', label: 'Outside money', icon: 'lock', href: '/connections/outside-money', area: 'settings', labelKey: 'c_outsidemoney.title' },
    { id: 'workspace-connections', label: 'Connections', icon: 'lock', href: '/connections', area: 'settings' },
    { id: 'assistant-keys', label: 'Assistant keys', icon: 'lock', href: '/assistant-keys', area: 'settings', labelKey: 'c_personal.aks_nav' },
    { id: 'settings-interfaces', label: 'Apps and devices', icon: 'sliders', href: '/settings/interfaces', area: 'settings', labelKey: 'c_personal.ifc_nav' },
    { id: 'settings-notifications', label: 'Notifications', icon: 'flag', href: '/settings/notifications', area: 'settings', labelKey: 'c_personal.phn_nav' },
    // Lane notifier (W-0736): quiet hours, digest times, channels per priority and the record of the one notifier.
    // Lane atlas-boot (W-0693, W-0718): your point on the Atlas, organization and node points, the map background.
    { id: 'settings-map', label: 'Map', icon: 'map', href: '/settings/map', area: 'settings', labelKey: 'c_personal.atb_title' },
    { id: 'settings-record-translation', label: 'Record translation', icon: 'globe', href: '/settings/record-translation', area: 'settings', labelKey: 'c_personal.rtr_settings_title' },
    // Lane import-tools (W-0665): the import commands that run on the box, with the line to run and the last runs. The page starts nothing.
    { id: 'settings-import', label: 'Bring your data in', icon: 'file-text', href: '/settings/import', area: 'settings', labelKey: 'c_personal.imp_title' },
    { id: 'settings-notifier', label: 'Notifier', icon: 'flag', href: '/settings/notifier', area: 'settings', labelKey: 'c_personal.ntf_nav' },
    // Fleet 12: voice sounds (W-0731), a voice per brain (W-0732), assistant modes (W-0733) and watches (W-0737).
    { id: 'settings-voice-sounds', label: 'Voice sounds', icon: 'sliders', href: '/settings/voice-sounds', area: 'settings', labelKey: 'c_personal.vsn_title' },
    // W-1120: who gets the credit when a person signs up at an outside service.
    { id: 'settings-signup-credits', label: 'Sign-up credits', icon: 'link', href: '/settings/sign-up-credits', area: 'settings', labelKey: 'c_personal.suc_title' },
    { id: 'settings-assistant-voices', label: 'Assistant voices', icon: 'users', href: '/settings/assistant-voices', area: 'settings', labelKey: 'c_personal.bvc_title' },
    { id: 'settings-assistant-modes', label: 'Assistant modes', icon: 'list-checks', href: '/settings/assistant-modes', area: 'settings', labelKey: 'c_personal.amd_title' },
    { id: 'settings-watches', label: 'Watches', icon: 'flag', href: '/settings/watches', area: 'settings', labelKey: 'c_personal.wch_title' },
    // Lane milestones (W-0706): the person's own economy achievements, private unless shown on the profile.
    { id: 'settings-economy-achievements', label: 'Economy achievements', icon: 'award', href: '/settings/economy-achievements', area: 'settings', labelKey: 'c_personal.mls_eco_title' },
    { id: 'settings-sound', label: 'Sound and speakers', icon: 'play', href: '/settings/sound', area: 'settings', labelKey: 'c_personal.mdp_nav' },
    { id: 'settings-box-sound', label: 'Sound of the box', icon: 'play', href: '/settings/box-sound', area: 'settings', labelKey: 'c_personal.bxc_sound_title' },
    { id: 'device-settings', label: 'This device', icon: 'sliders', href: '/system/app', area: 'settings', labelKey: 'c_personal.set_nav_app' },
    { id: 'settings-boxes', label: 'My boxes', icon: 'building', href: '/settings/boxes', area: 'settings', labelKey: 'c_personal.nbx_nav' },
    { id: 'settings-sharing', label: 'Sharing', icon: 'users', href: '/settings/sharing', area: 'settings', labelKey: 'c_personal.cns_nav' },
    { id: 'settings-copies', label: 'Copies on other boxes', icon: 'refresh-cw', href: '/settings/copies', area: 'settings', labelKey: 'c_personal.rep_nav' },
    { id: 'settings-domains', label: 'Addresses and domains', icon: 'globe', href: '/settings/domains', area: 'settings', labelKey: 'c_personal.adr_nav' },
    // Lane dav-sync (W-0680): calendar and contact sync with phone apps.
    { id: 'settings-calendar-sync', label: 'Phone calendar sync', icon: 'refresh-cw', href: '/settings/calendar-sync', area: 'settings', labelKey: 'c_personal.dav_nav' },
    // Lane home-shares (W-0729, W-0723): the home file share, and calendar and task sync with another node of the same person.
    { id: 'settings-profile-card', label: 'Profile card', icon: 'user', href: '/settings/profile-card', area: 'settings', labelKey: 'c_personal.pfc_title' },
    { id: 'settings-open-profile', label: 'Open profile', icon: 'globe', href: '/settings/open-profile', area: 'settings', labelKey: 'c_outsocial.op_title' },
    { id: 'settings-post-copies', label: 'Copies of post media', icon: 'film', href: '/settings/post-copies', area: 'settings', labelKey: 'c_personal.mdc_title' },
    { id: 'settings-credential-homes', label: 'Homes for my credentials', icon: 'lock', href: '/connections/homes', area: 'settings', labelKey: 'c_personal.crh_title' },
    { id: 'settings-node-care', label: 'Watch and copies', icon: 'shield', href: '/settings/node-care', area: 'settings', labelKey: 'c_personal.nwc_title' },
    { id: 'settings-folders', label: 'Home folders', icon: 'folder', href: '/settings/folders', area: 'settings', labelKey: 'c_personal.hsh_title' },
    { id: 'settings-own-sync', label: 'Your other boxes', icon: 'refresh-cw', href: '/settings/own-sync', area: 'settings', labelKey: 'c_personal.hsh_sync_title' },
    { id: 'settings-runs-where', label: 'What runs where', icon: 'map', href: '/settings/runs-where', area: 'settings', labelKey: 'c_personal.ncp_nav' },
    // Lane account-close-export (W-0651): export my data, close my account.
    { id: 'settings-mail', label: 'Mail on this box', icon: 'mail', href: '/settings/mail', area: 'settings', labelKey: 'c_personal.nml_title' },
    { id: 'settings-my-data', label: 'My data', icon: 'lock', href: '/settings/my-data', area: 'settings', labelKey: 'c_personal.ace_nav' },
    /* ---- My node */
    { id: 'node-home', label: 'This box', icon: 'sliders', href: '/node', area: 'mynode' },
    { id: 'node-people', label: 'Accounts on this box', icon: 'users', href: '/node/people', area: 'mynode' },
    { id: 'node-health', label: 'Box health', icon: 'sliders', href: '/node/health', area: 'mynode' },
    { id: 'node-backups', label: 'Backups', icon: 'lock', href: '/node/backups', area: 'mynode' },
    { id: 'node-data', label: 'Datastores and permissions', icon: 'lock', href: '/node/data', area: 'mynode' },
    { id: 'node-sharing', label: 'Links and peers', icon: 'users', href: '/settings/sharing?part=links', area: 'mynode' },
    { id: 'node-bundles', label: 'Tools to add', icon: 'plus', href: '/node/bundles', area: 'mynode' },
    { id: 'node-parity', label: 'Home assistant parity', icon: 'list-checks', href: '/node/parity', area: 'mynode', labelKey: 'c_personal.pty_title' },
    // Lane media-worker (W-0633): the media worker of the node.
    { id: 'node-media-worker', label: 'Media worker', icon: 'play', href: '/node/media-worker', area: 'mynode', labelKey: 'c_personal.mwk_title' },
    // Lane monitoring (W-0724, W-0739): Zabbix problems, UniFi devices and the topology tree.
    { id: 'machines', label: 'Machines and network', icon: 'sliders', href: '/machines', area: 'mynode', labelKey: 'c_personal.mon_title' },
    { id: 'machines-graph', label: 'Graph', icon: 'sliders', href: '/machines/graph', area: 'mynode', labelKey: 'c_personal.nvc_title' },
    { id: 'node-assistant-start', label: 'Meet your assistant', icon: 'message-square', href: '/node/assistant/start', area: 'mynode', labelKey: 'c_personal.prg_node_assistant_start', sitemap: false },
    { id: 'node-assistant-shared', label: 'Assistant for everyone', icon: 'users', href: '/node/assistant/shared', area: 'mynode', labelKey: 'c_personal.afl_nav' },
    { id: 'node-assistant-agent', label: 'Coding agent', icon: 'file-text', href: '/node/assistant/agent', area: 'mynode', labelKey: 'c_personal.cab_nav' },
    { id: 'node-commands', label: 'Maintenance', icon: 'sliders', href: '/node/commands', area: 'mynode', labelKey: 'c_personal.acl_nav_commands' },
    { id: 'node-lab', label: 'Assistant lab', icon: 'check', href: '/node/lab', area: 'mynode', labelKey: 'c_personal.acl_nav_lab' },
    { id: 'node-community-dormant', label: 'Hosting a community on this box', icon: 'info', href: '/node/community-dormant', area: 'mynode', labelKey: 'c_personal.lin_title' },
    // Lane satellite-node (W-0722, W-0723, W-0726): full or satellite, and joining this box to its main node.
    { id: 'node-kind', label: 'Box kind and main box', icon: 'sliders', href: '/node/kind', area: 'mynode', labelKey: 'c_personal.sat_nav' },
    { id: 'node-update', label: 'Update', icon: 'sliders', href: '/node/update', area: 'mynode', labelKey: 'c_personal.nup_nav' },
    { id: 'node-change-lab', label: 'Change lab', icon: 'sliders', href: '/node/lab/changes', area: 'mynode', labelKey: 'c_personal.lab_nav' },
    { id: 'node-code-work', label: 'Code changes', icon: 'sliders', href: '/node/code', area: 'mynode', labelKey: 'c_personal.cdw_title' },
    { id: 'node-reach', label: 'Reach from outside', icon: 'globe', href: '/node/reach', area: 'mynode', labelKey: 'c_personal.tun_nav' },
    { id: 'node-zone', label: 'Names of this box', icon: 'globe', href: '/node/zone', area: 'mynode', labelKey: 'c_personal.znr_nav' },
    { id: 'node-local-names', label: 'Names at home', icon: 'globe', href: '/node/local-names', area: 'mynode', labelKey: 'c_personal.lcn_title' },
    // W-1112: the open ports of this box and its firewall.
    { id: 'node-exposed', label: 'What is open', icon: 'shield', href: '/node/exposed', area: 'mynode', labelKey: 'c_personal.exp_title' },
    { id: 'node-controls', label: 'Remote login', icon: 'device', href: '/node/controls', area: 'mynode', labelKey: 'c_personal.bxc_login_title' },
    // W-1112: the private network between linked boxes.
    { id: 'node-network', label: 'Private network', icon: 'link', href: '/node/network', area: 'mynode', labelKey: 'c_personal.pvn_title' },
    { id: 'node-my-devices', label: 'My phones and computers', icon: 'phone', href: '/node/my-devices', area: 'mynode', labelKey: 'c_personal.pdv_title' },
    { id: 'node-signing', label: 'Signing program', icon: 'file-text', href: '/node/signing', area: 'mynode', labelKey: 'c_personal.sgp_title' },
    /* ---- Screens and broadcasts */
    { id: 'display-picker', label: 'Who is using this display', icon: 'users', href: '/display', area: 'screens', labelKey: 'c_personal.prg_display_picker' },
    { id: 'display-home', label: 'Display home', icon: 'home', href: '/workspace?part=display', area: 'screens', labelKey: 'c_personal.prg_display_home' },
    { id: 'display-guest', label: 'Guest display', icon: 'user', href: '/display/guest', area: 'screens', labelKey: 'c_personal.prg_display_guest' },
    // Lane layouts-undo (W-0734): the screens of a display, a layout of tiles.
    { id: 'display-screens', label: 'Screens', icon: 'home', href: '/display/screens', area: 'screens', labelKey: 'c_personal.lay_title' },
    { id: 'display-box', label: 'Display box', icon: 'sliders', href: '/display/box', area: 'screens', labelKey: 'c_personal.dbx_title' },
    { id: 'broadcast-send', label: 'Send a stream from another tool', icon: 'play', href: '/broadcasts/send', area: 'screens', labelKey: 'c_personal.prg_broadcast_send' },
    { id: 'broadcast-other-box', label: 'Broadcast a room on another box', icon: 'radio', href: '/broadcasts/rooms', area: 'screens', labelKey: 'c_personal.awr_title' },
    /* Work row W-0923: the phone as a remote and a keyboard for one of the person's own screens. */
    { id: 'device-remote', label: 'Remote for a screen', icon: 'sliders', href: '/remote', area: 'screens', labelKey: 'c_personal.prg_device_remote' },
    /* Pages a screen or a car opens by itself. A person does not pick them from a menu. */
    { id: 'device-pair', label: 'Connect this screen', icon: 'plus', href: '/pair', area: 'screens', labelKey: 'c_personal.prg_device_pair', sitemap: false },
    { id: 'device-car', label: 'Car screen', icon: 'message-square', href: '/car', area: 'screens', labelKey: 'c_personal.prg_device_car', sitemap: false },
    /* ---- Rooms & the square */
    { id: 'live-rooms', label: 'Live rooms', icon: 'users', href: '/rooms', area: 'rooms' },
    { id: 'public-square', label: 'Community', icon: 'users', href: '/civic/square', area: 'rooms', contract: 'social/social-home.html' },
    { id: 'halls', label: 'The halls (testimony)', icon: 'landmark', href: '/civic/halls', area: 'rooms', contract: 'shared/live-room.html?variant=townhall', phase: 6 },
    { id: 'commons-square', label: 'The live square', icon: 'message-square', href: '/civic/commons/square', area: 'rooms', contract: 'shared/live-room.html?variant=group', phase: 6 },
    { id: 'commons-halls', label: 'Live halls', icon: 'landmark', href: '/civic/commons/halls', area: 'rooms', contract: 'shared/live-room.html?variant=committee', phase: 6 },
    { id: 'rooms', label: 'Private rooms & messages', icon: 'lock', href: '/civic/rooms', area: 'rooms', contract: 'groups/groups-home.html', phase: 3 },
    { id: 'petitions', label: 'Petitions', icon: 'file-text', href: '/civic/petitions', area: 'rooms', contract: 'civic/petitions.html' },
    { id: 'room-new', label: 'Start a private room', icon: 'plus', href: '/civic/rooms/new', area: 'rooms', labelKey: 'c_personal.prg_room_new', sitemap: false },
    /* Guest calls (W-0782 to W-0786, W-0790): the call page of a person with no account, and the page after it. */
    { id: 'guest-call', label: 'A call as a guest', icon: 'users', href: '/guest-call', area: 'rooms', labelKey: 'c_personal.prg_guest_call', sitemap: false },
    { id: 'guest-call-after', label: 'After a guest call', icon: 'users', href: '/guest-call/after', area: 'rooms', labelKey: 'c_personal.prg_guest_call_after', sitemap: false },
    /* ---- Me & my account */
    { id: 'home', label: 'Today', icon: 'home', href: '/workspace?part=community', area: 'me', contract: 'civic/today.html', phase: 3 },
    /* The page a visitor sees before signing in. A signed-in person is sent on to Today. */
    { id: 'front-door', label: 'Front page', icon: 'globe', href: '/', area: 'me', labelKey: 'c_personal.prg_front_door', sitemap: false },
    { id: 'join', label: 'You’re invited (arrival)', icon: 'user', href: null, area: 'me', contract: 'civic/join.html', phase: 3 },
    { id: 'onboarding', label: 'Create your account', icon: 'user', href: '/register', area: 'me', contract: 'civic/onboarding.html' },
    /* The sign-in pages (routes/auth.php). A person reaches them from the front page, not from a menu. */
    { id: 'sign-in', label: 'Sign in', icon: 'lock', href: '/login', area: 'me', labelKey: 'c_personal.prg_sign_in', sitemap: false },
    { id: 'sign-in-forgot', label: 'Forgot your password', icon: 'lock', href: '/forgot', area: 'me', labelKey: 'c_personal.nml_forgot_title', sitemap: false },
    { id: 'sign-in-verify', label: 'Second sign-in step', icon: 'lock', href: '/login/verify', area: 'me', labelKey: 'c_personal.prg_sign_in_verify', sitemap: false },
    { id: 'residency', label: 'Say where you live', icon: 'map-pin', href: '/civic/residency', area: 'me', contract: 'civic/residency.html' },
    { id: 'relocation', label: 'Move somewhere new', icon: 'map', href: '/civic/relocation', area: 'me', contract: 'civic/relocation.html' },
    { id: 'my-record', label: 'My profile', icon: 'file-text', href: '/civic/record', area: 'me', contract: 'civic/my-civic-life.html' },
    { id: 'identity', label: 'Confirm who you are', icon: 'shield', href: '/civic/identity', area: 'me', labelKey: 'c_personal.prg_identity' },
    /* One person's public profile. The address needs ?who=, so it is opened from a name, not from a menu. */
    { id: 'person-profile', label: 'A person’s profile', icon: 'user', href: '/people', area: 'me', labelKey: 'c_personal.prg_person_profile', sitemap: false },
    { id: 'achievements', label: 'Achievements', icon: 'award', href: '/achievements', area: 'me', contract: 'social/achievements.html' },
    /* ---- A place’s elections */
    { id: 'candidacy', label: 'Stand for office', icon: 'user', href: '/elections/candidacy', area: 'elections', contract: 'electoral/candidacy-registration.html' },
    { id: 'elections', label: 'An election', icon: 'clock', href: '/elections', area: 'elections', contract: 'electoral/election-detail.html' },
    { id: 'open-ballot', label: 'Open ballot', icon: 'vote', href: '/elections/open-ballot', area: 'elections', contract: 'electoral/open-ballot.html' },
    { id: 'ranked-ballot', label: 'Ranked ballot', icon: 'check', href: '/elections/ranked-ballot', area: 'elections', contract: 'electoral/ranked-ballot.html' },
    { id: 'results', label: 'Results', icon: 'bar-chart', href: '/elections/results', area: 'elections', contract: 'electoral/results.html' },
    { id: 'election-board-console', label: 'The election board', icon: 'shield', href: '/board', area: 'elections', contract: 'electoral/election-board-console.html', roles: ['R-08'] },
    /* ---- A place’s chamber */
    { id: 'legislature-home', label: 'The chamber', icon: 'landmark', href: '/legislature', area: 'chamber', contract: 'legislature/legislature-home.html', roles: ['R-09', 'R-10', 'R-11', 'R-12', 'R-13', 'R-29'] },
    { id: 'bills', label: 'Bills', icon: 'file-text', href: '/legislature/bills', area: 'chamber', contract: 'legislature/bills.html', roles: ['R-09', 'R-10', 'R-11', 'R-12', 'R-13'] },
    { id: 'committees', label: 'Committees', icon: 'users', href: '/legislature/committees', area: 'chamber', contract: 'legislature/committees.html', roles: ['R-09', 'R-10', 'R-11', 'R-12', 'R-13'] },
    { id: 'referendums', label: 'Referendums', icon: 'vote', href: '/legislature/referendums', area: 'chamber', contract: 'legislature/referendums.html', roles: ['R-09', 'R-10'] },
    { id: 'emergency-powers', label: 'Emergency powers', icon: 'alert-triangle', href: '/legislature/emergency-powers', area: 'chamber', contract: 'legislature/emergency-powers.html', roles: ['R-09', 'R-10'] },
    { id: 'oversight', label: 'Ethics & removals', icon: 'shield', href: '/legislature/oversight', area: 'chamber', contract: 'legislature/oversight.html', roles: ['R-09', 'R-10', 'R-29'] },
    { id: 'session-console', label: 'Run a session (Speaker)', icon: 'users', href: '/legislature/session', area: 'chamber', contract: 'legislature/session-console.html', roles: ['R-09', 'R-10'] },
    { id: 'speaker-tools', label: 'The Speaker', icon: 'landmark', href: '/legislature/speaker-tools', area: 'chamber', contract: 'legislature/speaker-tools.html', roles: ['R-10'] },
    { id: 'settings', label: 'The chamber’s rules', icon: 'sliders', href: '/legislature/settings', area: 'chamber', contract: 'legislature/settings.html', roles: ['R-09', 'R-10'] },
    /* ---- A place’s executive */
    { id: 'executive-home', label: 'The executive', icon: 'briefcase', href: '/executive', area: 'executive', contract: 'executive/executive-home.html', roles: ['R-14', 'R-15', 'R-16', 'R-17'] },
    /* + R-18 to match config/cga/surfaces.php: a department reporter was
       shown a prereq hint on the very surface they report to. */
    { id: 'departments', label: 'Departments', icon: 'building', href: '/executive/departments', area: 'executive', contract: 'executive/departments.html', roles: ['R-14', 'R-15', 'R-16', 'R-18', 'R-30'] },
    { id: 'executive-actions', label: 'Executive actions', icon: 'file-text', href: '/executive/actions', area: 'executive', contract: 'executive/executive-actions.html', roles: ['R-14', 'R-15', 'R-16'] },
    { id: 'department-reporting', label: 'Department reporting', icon: 'bar-chart', href: '/executive/reporting', area: 'executive', contract: 'executive/department-reporting.html', roles: ['R-18'] },
    /* ---- A place’s courts */
    { id: 'public-docket', label: 'The docket', icon: 'scale', href: '/judiciary/docket', area: 'courts', contract: 'judiciary/case-docket.html' },
    { id: 'judiciary-home', label: 'The courts', icon: 'scale', href: '/judiciary', area: 'courts', contract: 'judiciary/judiciary-home.html', roles: ['R-19', 'R-20', 'R-21', 'R-22'] },
    /* R-03 FIRST and deliberately: config/cga/surfaces.php:851 admits
       ['R-03','R-09','R-19','R-20'], and its F-IND-016 citation is the whole
       point — "Art. IV §5 — constitutional challenge filing; ANY INHABITANT,
       NO STANDING GATEKEEPER". The client listed R-19/R-20/R-21, so an
       ordinary resident was shown "Requires R-21" on the door to challenge a
       law, and R-09 — who files the F-LEG-035 supermajority override right
       here — was locked out too. R-21 was never a server role for this
       surface at all. There is no route-level gate; the menu WAS the gate. */
    { id: 'constitutional-challenge', label: 'Challenge a law', icon: 'scale', href: '/constitutional-challenges', area: 'courts', contract: 'judiciary/constitutional-challenge.html', roles: ['R-03', 'R-09', 'R-19', 'R-20'] },
    /* roles MATCH config/cga/surfaces.php:868 ['R-21','R-03'] deliberately.
       R-03 (any resident) is the one that matters: this surface carries
       F-IND-015, whose own metadata is availableTo R-03 and "confers R-21".
       Listing only R-21 meant the door that MAKES an advocate was disabled
       for everyone who was not already one — nobody could become an advocate
       through the UI at all. The route has no role gate and the controller
       ships can.register = (signed in AND not yet an advocate), so the server
       always intended this for non-advocates. Art. I — the bar is open. */
    { id: 'advocate-console', label: 'Advocates: register & file', icon: 'briefcase', href: '/judiciary/advocate', area: 'courts', contract: 'judiciary/advocate-console.html', roles: ['R-21', 'R-03'] },
    { id: 'juror-view', label: 'A juror’s view', icon: 'users', href: '/judiciary/jury', area: 'courts', contract: 'judiciary/juror-view.html', roles: ['R-22'] },
    /* ---- Organizations */
    { id: 'org-registry', label: 'Organizations', icon: 'building', href: '/organizations', area: 'organizations', contract: 'organizations/org-registry.html' },
    { id: 'co-determination', label: 'Worker seats on the board', icon: 'users', href: '/organizations/co-determination', area: 'organizations', contract: 'organizations/co-determination.html' },
    { id: 'transfers-conversions', label: 'Ownership changes', icon: 'refresh-cw', href: '/organizations/transfers-conversions', area: 'organizations', contract: 'organizations/transfers-conversions.html' },
    /* Lane body-homes (W-0624): every organization the person belongs to. The menu's "more" link opens it. */
    { id: 'org-mine', label: 'My organizations', icon: 'building', href: '/organizations/mine', area: 'organizations', labelKey: 'c_personal.bhm_org_mine' },
    /* Board elections and org economics are pages of ONE organization
       (/organizations/{organization}/board-elections and /economy). They have
       no row: a person opens them from the organization's own page. */
    /* ---- Places & their processes */
    { id: 'atlas', label: 'The Atlas', icon: 'globe', href: '/atlas', area: 'places', contract: 'atlas.html', phase: 7 },
    { id: 'jurisdiction-browser', label: 'Places', icon: 'globe', href: '/jurisdictions', area: 'places', contract: 'jurisdictions/jurisdiction-browser.html', phase: 5 },
    { id: 'legislatures', label: 'Legislative maps', icon: 'map', href: '/legislatures', area: 'places', contract: 'jurisdictions/district-mapper.html', phase: 5 },
    { id: 'reach', label: 'Reach', icon: 'bar-chart', href: '/reach', area: 'places', contract: 'social/legitimacy.html', phase: 7 },
    { id: 'bootstrap', label: 'Wake a place up', icon: 'globe', href: '/jurisdictions/bootstrap', area: 'places', contract: 'jurisdictions/bootstrap.html' },
    { id: 'union-formation', label: 'Merge places into a union', icon: 'users', href: '/jurisdictions/union-formation', area: 'places', contract: 'jurisdictions/union-formation.html' },
    { id: 'disintermediation', label: 'Remove a middle layer', icon: 'globe', href: '/jurisdictions/disintermediation', area: 'places', contract: 'jurisdictions/disintermediation.html' },
    { id: 'restoration', label: 'Rebuild a lost government', icon: 'refresh-cw', href: '/jurisdictions/restoration', area: 'places', contract: 'jurisdictions/restoration.html' },
    { id: 'federation', label: 'Between governments', icon: 'globe', href: '/federation', area: 'places', contract: 'jurisdictions/federation.html', phase: 4 },
    /* Order follows the mockup sidebar (shell-v2.js "Market · planned"), which
       declares NINE surfaces; the registry carried four. The five that were
       missing had no row at all, so MenuNav — which iterates only PLAYER_NAV
       and SITEMAP — could not render them even as "Planned": they were
       invisible rather than greyed.

       `href: null` IS the planned flag (there is no `planned:` key), so a row
       with no route behind it is an honest placeholder, not a dead link.
       Lane 13's v1 deliberately ships neither `exchange` (it trades org shares,
       and no ordinary org's cap table can be populated yet) nor `agreements` /
       `joint-ledgers` (tables exist, no read surface). `stipend` has no route
       of its own — it reads on the economy home page. */
    /* ---- Market */
    { id: 'market', label: 'Work & trade', icon: 'briefcase', href: '/economy', area: 'market', contract: 'economy/economy-home.html' },
    { id: 'exchange', label: 'The exchange', icon: 'bar-chart', href: '/economy/exchange', area: 'market', contract: 'economy/exchange.html' },
    { id: 'marketplace', label: 'The open market', icon: 'building', href: '/economy/market', area: 'market', contract: 'economy/marketplace.html' },
    { id: 'agreements', label: 'Agreements', icon: 'file-text', href: '/economy/agreements', area: 'market', contract: 'economy/agreements.html' },
    { id: 'wallet', label: 'My wallet', icon: 'lock', href: '/economy/wallet', area: 'market', contract: 'economy/wallet.html' },
    { id: 'joint-ledgers', label: 'Joint ledgers', icon: 'users', href: '/economy/joint-ledgers', area: 'market', contract: 'economy/joint-ledgers.html' },
    { id: 'units', label: 'Units & money', icon: 'sliders', href: '/economy/units', area: 'market', contract: 'economy/units.html' },
    { id: 'stipend', label: 'The civic stipend', icon: 'refresh-cw', href: '/economy/stipend', area: 'market', contract: 'economy/stipend.html' },
    { id: 'treasury', label: 'Public finance', icon: 'bar-chart', href: '/economy/treasury', area: 'market', contract: 'economy/treasury.html' },
    { id: 'economy-work', label: 'My work and hiring', icon: 'briefcase', href: '/economy/work', area: 'market', labelKey: 'c_personal.prg_economy_work' },
    { id: 'economy-linked', label: 'Payments between linked boxes', icon: 'refresh-cw', href: '/economy/linked', area: 'market', labelKey: 'c_personal.sec_eco_title' },
    { id: 'economy-help', label: 'Give and find help', icon: 'users', href: '/economy/help', area: 'market', labelKey: 'c_personal.prg_economy_help' },
    { id: 'resident-agreements', label: 'Agreements between people', icon: 'file-text', href: '/economy/resident-agreements', area: 'market', labelKey: 'c_personal.prg_resident_agreements' },
    /* ---- Learn & help */
    /* Work row W-0930: the search of the frame: pages of this registry and the items a person can read. */
    { id: 'search', label: 'Search', icon: 'search', href: '/search', area: 'help', labelKey: 'c_frame.search_title' },
    { id: 'role-explorer', label: 'Explore civic roles', icon: 'users', href: '/explore', area: 'help', contract: null },
    { id: 'journeys', label: 'Journeys', icon: 'list-checks', href: '/journeys', area: 'help', contract: 'index.html#journeys-h' },
    /* 'tour:start' is not an address. It starts the tour from the menu. The list of stops is the page below it. */
    { id: 'tour', label: 'Guided tour', icon: 'map', href: 'tour:start', area: 'help', contract: 'tour.html', phase: 1 },
    { id: 'tour-index', label: 'Tour stops', icon: 'map', href: '/tour', area: 'help', labelKey: 'c_personal.prg_tour_index' },
    { id: 'videos', label: 'Video library', icon: 'play', href: '/videos', area: 'help', labelKey: 'c_personal.prg_videos' },
    { id: 'learn', label: 'Learn & help', icon: 'graduation-cap', href: '/learn', area: 'help', contract: 'learn/learn-home.html' },
    /* Lane GF4: Learn by doing, every guided flow grouped by role (Pages/Learn/Flows.vue). */
    { id: 'learn-flows', label: 'Learn by doing', icon: 'play', href: '/learn/flows', area: 'help', contract: null },
    /* Lane T1: the grand tour plays every guided flow one after another, with a voice (Pages/Tour/Flows.vue). */
    { id: 'tour-flows', label: 'The grand tour', icon: 'play', href: '/tour/flows', area: 'help', contract: null, labelKey: 'c_flow_tour.title' },
    /* R-23 (authoring body's agent) files F-EDU-002 here. Role-gated, so MenuNav shows it live to holders and dead-with-hint to others; the page itself stays readable (read-everywhere) and the engine is the real gate on publish. No mockup rel yet, so contract: null. */
    { id: 'material-manager', label: 'Manage training material', icon: 'file-text', href: '/learn/manage', area: 'help', contract: null, roles: ['R-23'] },
    /* W-0449 — the video manager. Video publication is an OPERATOR tool, temporary during development (operator ruling 2026-09-16): the row carries NO roles key (the operator-only idiom, like operator/home and system/translations), the page reads for everyone (read-everywhere), and the controller gates upload/assign on is_operator. No mockup rel, so contract: null. */
    { id: 'video-manager', label: 'Manage videos', icon: 'play', href: '/videos/manage', area: 'help', contract: null },
    { id: 'support-report', label: 'Report an issue', icon: 'flag', href: '/support/report', area: 'help', contract: 'support/report.html' },
    { id: 'support-tickets', label: 'Your reports', icon: 'list-checks', href: '/support/tickets', area: 'help', contract: 'support/tickets.html' },
    { id: 'accessibility', label: 'Accessibility', icon: 'shield', href: '/system/accessibility', area: 'help', contract: 'shared/accessibility.html' },
    { id: 'constitutional-questions', label: 'Constitutional questions', icon: 'file-text', href: '/system/constitutional-questions', area: 'help', contract: 'shared/constitutional-questions.html' },
    /* ---- Records & the clock */
    { id: 'public-records', label: 'Public records', icon: 'file-text', href: '/system/public-records', area: 'records', contract: 'system/public-records.html' },
    { id: 'audit-chain', label: 'The audit chain', icon: 'lock', href: '/system/audit-chain', area: 'records', contract: 'system/audit-chain.html' },
    { id: 'amendments', label: 'Amendments', icon: 'file-text', href: '/system/amendments', area: 'records', contract: 'system/amendments.html' },
    { id: 'term-sync', label: 'Terms end together', icon: 'refresh-cw', href: '/system/term-sync', area: 'records', contract: 'system/term-sync.html' },
    { id: 'clocks', label: 'The clocks', icon: 'clock', href: '/system/clocks', area: 'records', contract: 'shared/clocks.html', public: true }, // public read (RULED §10-8)
    /* ---- Run a node */
    { id: 'setup-wizard', label: 'Box setup', icon: 'sliders', href: '/setup', area: 'node', contract: 'system/setup.html' },
    /* The steps of first setup. The node opens the right one by itself. */
    { id: 'setup-mode', label: 'Choose how this box joins', icon: 'sliders', href: '/setup/mode', area: 'node', labelKey: 'c_personal.prg_setup_mode', sitemap: false },
    { id: 'setup-operator', label: 'Set up your box', icon: 'sliders', href: '/setup/operator', area: 'node', labelKey: 'c_personal.prg_setup_operator', sitemap: false },
    { id: 'setup-join', label: 'Join an existing mesh', icon: 'globe', href: '/setup/join', area: 'node', labelKey: 'c_personal.prg_setup_join', sitemap: false },
    { id: 'setup-bootstrap', label: 'Set up this box', icon: 'sliders', href: '/setup/bootstrap', area: 'node', labelKey: 'c_personal.prg_setup_bootstrap', sitemap: false },
    { id: 'setup-flow', label: 'Set up the map: places first, then districts', icon: 'sliders', href: '/setup/flow', area: 'node', labelKey: 'c_personal.sfl_title', sitemap: false },
    { id: 'setup-personal', label: 'First run for one person', icon: 'user', href: '/setup/personal', area: 'node', labelKey: 'c_personal.prg_setup_personal', sitemap: false },
    /* Lane S1: the first start, full screen, before the setup steps. */
    { id: 'first-start', label: 'Welcome and first start', icon: 'user', href: '/first-start', area: 'node', labelKey: 'c_firststart.page_title', sitemap: false },
    /* Setup flow wave V1 (W-0767): walk every setup step with sample answers. Nothing is saved. */
    { id: 'setup-rehearsal', label: 'Rehearse setup', icon: 'sliders', href: '/setup/rehearsal', area: 'node', labelKey: 'c_personal.srh_title', sitemap: false },
    /* Setup flow wave V2 (W-0790): every setup step with its state, and the page of one stage. */
    { id: 'setup-stage', label: 'Every setup step', icon: 'list-checks', href: '/setup/stage/all', area: 'node', labelKey: 'c_personal.prg_setup_stage', sitemap: false },
    /* Setup flow S8.6 (W-0788): the community walk, three pages from your own place. */
    { id: 'setup-walk', label: 'Walk the community tools', icon: 'map', href: '/setup/walk/S8.6', area: 'node', labelKey: 'c_personal.prg_setup_walk', sitemap: false },
    /* Setup flow S8.4 (W-0788): say where you live, the setup step. */
    { id: 'setup-home', label: 'Say where you live', icon: 'map-pin', href: '/setup/walk/S8.4', area: 'node', labelKey: 'c_personal.prg_setup_home', sitemap: false },
    /* Setup flow stage 8 (W-0790): the host steps S8.1, S8.2, S8.3 and S8.5, and the money part S8.4a (person step P10). */
    { id: 'setup-data', label: 'Community data', icon: 'map', href: '/setup/walk/S8.1', area: 'node', labelKey: 'c_personal.prg_setup_data', sitemap: false },
    { id: 'setup-rules', label: 'Founding rules', icon: 'file-text', href: '/setup/walk/S8.2', area: 'node', labelKey: 'c_personal.prg_setup_rules', sitemap: false },
    { id: 'setup-roles', label: 'Founding roles and channels', icon: 'users', href: '/setup/walk/S8.3', area: 'node', labelKey: 'c_personal.prg_setup_roles', sitemap: false },
    { id: 'setup-host', label: 'Host for other boxes', icon: 'globe', href: '/setup/walk/S8.5', area: 'node', labelKey: 'c_personal.prg_setup_host', sitemap: false },
    { id: 'setup-money', label: 'Money and the market', icon: 'briefcase', href: '/setup/walk/S8.4a', area: 'node', labelKey: 'c_personal.prg_setup_money', sitemap: false },
    /* Setup flow (W-0790): the page of one stage or one step, /setup/stage/<id>. The address of a
       stage opens its first step. `match` names every such address for the Learn drawer
       (pageLearn.js pageForUrl); /setup/stage/all is the row setup-stage. */
    { id: 'setup-stage-step', label: 'One setup stage', icon: 'list-checks', href: '/setup/stage/S1', area: 'node', labelKey: 'c_personal.prg_setup_stage_step', sitemap: false, match: '^/setup/stage/(?!all$)[A-Za-z0-9.]+$' },
    { id: 'operator-home', label: 'Box overview', icon: 'sliders', href: '/operator', area: 'node', contract: 'operator/operator-home.html' },
    { id: 'operator-roles', label: 'Roles & channels', icon: 'users', href: '/operator/roles', area: 'node', contract: 'operator/roles.html' },
    { id: 'operator-mesh', label: 'Mesh & peers', icon: 'globe', href: '/operator/mesh', area: 'node', contract: 'operator/mesh.html' },
    { id: 'operator-identity', label: 'Identity', icon: 'lock', href: '/operator/identity', area: 'node', contract: 'operator/identity.html' },
    { id: 'operator-versioning', label: 'Versions & upgrades', icon: 'refresh-cw', href: '/operator/versioning', area: 'node', contract: 'operator/versioning.html' },
    { id: 'operator-dns', label: 'DNS & certificates', icon: 'lock', href: '/operator/dns', area: 'node', contract: 'operator/dns.html' },
    { id: 'operator-moderation', label: 'Moderation & the legal floor', icon: 'shield', href: '/operator/moderation', area: 'node', contract: 'operator/moderation.html' },
    { id: 'operator-operations', label: 'Operations (legacy console)', icon: 'sliders', href: '/operator/operations', area: 'node', contract: 'operator/console.html' },
    { id: 'federation-console', label: 'Federation console', icon: 'globe', href: '/operator/federation', area: 'node', contract: 'operator/mesh.html' },
    { id: 'operator-node', label: 'Box profile', icon: 'sliders', href: '/operator/node', area: 'node', labelKey: 'c_personal.prg_operator_node' },
    /* The mockup sidebar ends with this section (shell-v2.js "For the build
       team") — V3 synthesis S6. The four dev kits are app-ahead surfaces with
       no mockup rel (contract: null); they only register server-side in
       sandbox/local, so they carry `sandbox: true` and MenuNav hides them on
       a non-demo world instead of rendering a dead link. Coverage and the
       style guide have no app page yet — Planned, per the registry idiom. */
    /* ---- For the build team */
    { id: 'coverage', label: 'Coverage', icon: 'check', href: '/coverage', area: 'build-team', contract: 'shared/coverage.html' },
    { id: 'coverage-ops', label: 'Coverage matrix', icon: 'check', href: '/coverage-ops', area: 'build-team', contract: 'shared/coverage-ops.html' },
    { id: 'styleguide', label: 'Style guide', icon: 'sliders', href: null, area: 'build-team', contract: 'shared/styleguide.html' },
    { id: 'electoral-kit', label: 'Electoral kit', icon: 'vote', href: '/dev/electoral-kit', area: 'build-team', contract: null, sandbox: true },
    { id: 'legislature-kit', label: 'Legislature kit', icon: 'landmark', href: '/dev/legislature-kit', area: 'build-team', contract: null, sandbox: true },
    { id: 'executive-kit', label: 'Executive & orgs kit', icon: 'briefcase', href: '/dev/executive-kit', area: 'build-team', contract: null, sandbox: true },
    { id: 'judiciary-kit', label: 'Judiciary kit', icon: 'scale', href: '/dev/judiciary-kit', area: 'build-team', contract: null, sandbox: true },
    { id: 'building', label: 'Build progress', icon: 'check', href: '/building', area: 'build-team', contract: null },
    { id: 'translations', label: 'Translations', icon: 'globe', href: '/system/translations', area: 'build-team', labelKey: 'c_personal.prg_translations' },
    /* The console that fills a test world with simulated people. A demo class box only
       (`demoBox: true`, work row W-1023): MenuNav hides the row on a live box, and the
       address answers "not found" there. */
    { id: 'simworld', label: 'Simulated world', icon: 'users', href: '/simworld', area: 'build-team', labelKey: 'c_personal.prg_simworld', demoBox: true },
];

/* ------------------------------------------------------------- the menus
   Each menu is a list of page ids in the order the menu shows them. A menu
   holds no address: the address always comes from the page's row above. */

/* The main destinations at the top of the menu. An item may show a page under
   another name and icon; `id` is then the name of that menu item. */
const PLAYER_MENU = [
    { page: 'live-rooms' },
    { page: 'workspace-home', id: 'workspace', label: 'My workspace', icon: 'clock' },
    { page: 'node-home', id: 'my-node', label: 'My box', icon: 'sliders' },
    { page: 'jurisdiction-browser', icon: 'map' },
    { page: 'public-square' },
    { page: 'market' },
    { page: 'learn' },
    { page: 'my-record', icon: 'user' },
];

/* The Settings list: [key a page passes as `current`, page id, name of the
   label in c_personal, 'operator' when only a node operator sees the item].
   The hint under each label is the label's key with `_hint` added. */
const SETTINGS_MENU = [
    ['home', 'settings-home', 'set_nav_home'],
    ['profile', 'profile-settings', 'set_nav_profile'],
    ['household', 'household', 'set_nav_household'],
    ['audience', 'settings-audience', 'aur_nav'],
    ['locked-area', 'settings-locked-area', 'lck_title'],
    ['join-approval', 'settings-join-approval', 'jap_title'],
    ['mesh-health', 'settings-mesh-health', 'mhl_nav'],
    ['two-node-check', 'settings-two-node-check', 'tnc_title'],
    ['relationships', 'settings-relationships', 'rrl_tie_nav'],
    ['voice-print', 'settings-voice-print', 'pas_print_title'],
    ['posts', 'posts', 'cpo_nav'],
    ['sites', 'settings-sites', 'sit_nav'],
    ['toolkits', 'settings-toolkits', 'tkp_nav'],
    ['articles', 'settings-articles', 'lpo_title'],
    ['tools', 'settings-tools', 'set_nav_tools'],
    ['memory', 'settings-memory', 'set_nav_memory'],
    ['security', 'workspace-security', 'set_nav_security'],
    ['services', 'workspace-services', 'set_nav_services'],
    ['connection-offer', 'settings-connection-offer', 'cnl_nav'],
    ['outside-chats', 'settings-outside-chats', 'clk_title'], // W-1118
    ['keys', 'workspace-connections', 'set_nav_keys'],
    ['outside-money', 'workspace-outside-money', 'omy_nav'],
    ['signup-credits', 'settings-signup-credits', 'suc_title'],
    ['assistant-keys', 'assistant-keys', 'aks_nav'],
    ['interfaces', 'settings-interfaces', 'ifc_nav'],
    ['notifications', 'settings-notifications', 'phn_nav'],
    ['notifier', 'settings-notifier', 'ntf_nav'],
    ['map', 'settings-map', 'atb_title'],
    ['record-translation', 'settings-record-translation', 'rtr_settings_title', 'operator'],
    ['watches', 'settings-watches', 'wch_title'],
    ['economy-achievements', 'settings-economy-achievements', 'mls_eco_title'],
    ['voice-sounds', 'settings-voice-sounds', 'vsn_title'],
    ['assistant-voices', 'settings-assistant-voices', 'bvc_title'],
    ['assistant-modes', 'settings-assistant-modes', 'amd_title'],
    ['sound', 'settings-sound', 'mdp_nav'],
    ['box_sound', 'settings-box-sound', 'bxc_sound_title', 'operator'],
    ['app', 'device-settings', 'set_nav_app'],
    ['boxes', 'settings-boxes', 'nbx_nav'],
    ['sharing', 'settings-sharing', 'cns_nav'],
    ['copies', 'settings-copies', 'rep_nav'],
    ['outside', 'outside', 'olc_nav'],
    ['domains', 'settings-domains', 'adr_nav'],
    ['calendar-sync', 'settings-calendar-sync', 'dav_nav'],
    ['runs-where', 'settings-runs-where', 'ncp_nav'],
    ['my-data', 'settings-my-data', 'ace_nav'],
    ['mail', 'settings-mail', 'nml_title'],
    ['profile-card', 'settings-profile-card', 'pfc_title'],
    ['open-profile', 'settings-open-profile', 'opf_nav'],
    ['post-copies', 'settings-post-copies', 'mdc_title'],
    ['credential-homes', 'settings-credential-homes', 'crh_title'],
    ['node-care', 'settings-node-care', 'nwc_title'],
    ['folders', 'settings-folders', 'hsh_title'],
    ['own-sync', 'settings-own-sync', 'hsh_sync_title'],
    ['access', 'accessibility', 'set_nav_access'],
    ['people', 'node-people', 'set_nav_people', 'operator'],
    ['backups', 'node-backups', 'set_nav_backups', 'operator'],
    ['reach', 'node-reach', 'tun_nav', 'operator'],
    ['zone', 'node-zone', 'znr_nav', 'operator'],
    ['local_names', 'node-local-names', 'lcn_title', 'operator'],
    ['exposed', 'node-exposed', 'exp_title', 'operator'],
    ['box_controls', 'node-controls', 'bxc_login_title', 'operator'],
    ['private_network', 'node-network', 'pvn_title', 'operator'],
    ['my_devices', 'node-my-devices', 'pdv_title'],
    ['signing', 'node-signing', 'sgp_title', 'operator'],
    ['assistant_shared', 'node-assistant-shared', 'afl_nav', 'operator'],
    ['agent', 'node-assistant-agent', 'cab_nav', 'operator'],
    ['commands', 'node-commands', 'acl_nav_commands', 'operator'],
    ['lab', 'node-lab', 'acl_nav_lab', 'operator'],
];

/* The tabs on the node pages: [key a page passes as `current`, page id]. */
const NODE_MENU = [
    ['home', 'node-home'],
    ['data', 'node-data'],
    ['sharing', 'node-sharing'],
    ['bundles', 'node-bundles'],
];

/* The host pages: [key a page passes as `current`, page id, group, name on the tab]. */
const HOST_MENU = [
    ['overview', 'operator-home', 'overview', 'Overview'],
    ['roles', 'operator-roles', 'roles', 'Capabilities'],
    ['mesh', 'operator-mesh', 'network', 'Peers and sync'],
    ['federation', 'federation-console', 'network', 'Connections and access'],
    ['operations', 'operator-operations', 'settings', 'Resources and services'],
    ['dns', 'operator-dns', 'settings', 'DNS and certificates'],
    ['identity', 'operator-identity', 'settings', 'Identity and devices'],
    ['node', 'operator-node', 'settings', 'Box profile'],
    ['versioning', 'operator-versioning', 'settings', 'Versions and upgrades'],
    ['moderation', 'operator-moderation', 'settings', 'Moderation'],
];

/* The screen bar: groups of tabs, each tab a [page id, sign shown before the name]. */
const JARVIS_MENU = [
    ['home', [['workspace-home', '⌂'], ['workspace-questions', '?']]],
    ['talk', [['workspace-jarvis', '✦'], ['workspace-voice', '●'], ['workspace-phone', '☎'], ['workspace-receptionist', '☏'],
        ['workspace-texts', '✉'], ['workspace-inbox', '✉'], ['workspace-contacts', '☺']]],
    ['plan', [['workspace-calendar', '▦'], ['workspace-tasks', '✓'], ['workspace-task-lists', '☰'], ['workspace-routines', '↻'], ['workspace-dashboards', '▥'], ['workspace-notes', '✎'], ['workspace-timers', '◷'], ['workspace-workouts', '◆']]],
    ['media', [['workspace-media', '▶'], ['workspace-music', '♪'], ['workspace-content', '✂']]],
    ['system', [['node-health', '◔'], ['workspace-devices', '⌂'], ['workspace-pipelines', '⇄'], ['workspace-services', '⚙'], ['machines', '▤'], ['display-screens', '▣'], ['display-box', '⏏']]],
];

/* The tiles on the workspace home page. */
const TILE_MENU = [
    'workspace-phone', 'workspace-calendar', 'workspace-texts', 'workspace-contacts', 'workspace-inbox', 'workspace-jarvis',
    'workspace-voice', 'workspace-pipelines', 'workspace-media', 'workspace-notes', 'workspace-tasks', 'node-health',
    'workspace-devices', 'workspace-questions', 'workspace-services', 'workspace-routines', 'workspace-dashboards',
];

/* Lane body-homes (W-0624): the bodies menu. One entry for each household and each organization
   of the person comes from the shared page data `bodies`. Each kind is
   [kind, page id of its home, how the id joins the address ('query' adds ?id=, 'path' adds /id),
   page id of the "more" link, page id of the entry that starts the first one, or null]. */
const BODY_MENU = [
    ['household', 'household', 'query', 'household', 'household'],
    ['organization', 'org-registry', 'path', 'org-mine', null],
];

/* ------------------------------------------------- what other code reads
   Everything below is worked out from the rows and the menu lists. */

const MENU_PAGE_IDS = {
    player: PLAYER_MENU.map((item) => item.page),
    settings: SETTINGS_MENU.map(([, page]) => page),
    node: NODE_MENU.map(([, page]) => page),
    host: HOST_MENU.map(([, page]) => page),
    jarvis: JARVIS_MENU.flatMap(([, tabs]) => tabs.map(([page]) => page)),
    tiles: TILE_MENU,
};
const AREA_BY_KEY = Object.fromEntries(AREAS.map((area) => [area.key, area]));

/** The menus one page shows in. 'sitemap' is the full map in the main menu. */
function menusOf(row) {
    const names = Object.keys(MENU_PAGE_IDS).filter((name) => MENU_PAGE_IDS[name].includes(row.id));
    return row.sitemap === false ? names : ['sitemap', ...names];
}

/** Every page, with its kit, its label key and its menus filled in. */
export const PAGES = PAGE_ROWS.map((row) => ({
    ...row,
    kit: row.kit ?? AREA_BY_KEY[row.area]?.kit ?? 'individual',
    labelKey: row.labelKey ?? 'c_navigation.' + row.id,
    menus: menusOf(row),
}));

const PAGE_BY_ID = Object.fromEntries(PAGES.map((page) => [page.id, page]));

/** One page by its id. A wrong id is a mistake in a menu list, so it stops the app at once. */
export function pageById(id) {
    const found = PAGE_BY_ID[id];
    if (!found) throw new Error('The page registry has no page named ' + id);
    return found;
}

/** The address of one page, by its id. */
export function pageHref(id) {
    return pageById(id).href;
}

/** The main destinations, in the shape the menu reads: id, label, icon, href. */
export const PLAYER_NAV = PLAYER_MENU.map(({ page, ...shown }) => {
    const base = pageById(page);
    return { ...base, ...shown, labelKey: shown.id ? 'c_navigation.' + shown.id : base.labelKey, page };
});

/** The full map: every area with the pages that belong to it. */
export const SITEMAP = AREAS.map((area) => ({
    key: area.key,
    title: area.title,
    titleKey: area.titleKey ?? 'c_navigation.section_' + area.key,
    items: PAGES.filter((page) => page.area === area.key && page.sitemap !== false),
}));

/** The Settings list. `label` is the English name; labelKey and hintKey name the shown text. */
/* Lane F1 (the one frame, design public/design/frame): Settings in seven groups. Each group has
   a space for its mark. The This box group holds the box settings; its owner-only items keep
   their operator mark. Every SETTINGS_MENU key has a group (pinned in tests/js/spaces.test.mjs). */
export const SETTINGS_GROUPS = [
    { id: 'you', space: 'me', icon: 'user', labelKey: 'c_frame.set_grp_you', label: 'You' },
    { id: 'look', space: 'me', icon: 'sliders', labelKey: 'c_frame.set_grp_look', label: 'Look and sound' },
    { id: 'assist', space: 'me', icon: 'sparkles', labelKey: 'c_frame.set_grp_assist', label: 'Assistant' },
    { id: 'screens', space: 'household', icon: 'bell', labelKey: 'c_frame.set_grp_screens', label: 'Screens and devices' },
    { id: 'share', space: 'household', icon: 'users', labelKey: 'c_frame.set_grp_share', label: 'Sharing' },
    { id: 'posts', space: 'me', icon: 'message-square', labelKey: 'c_frame.set_grp_posts', label: 'Posts and websites' },
    { id: 'box', space: 'box', icon: 'box', labelKey: 'c_frame.set_grp_box', label: 'This box' },
];
const SETTINGS_GROUP_OF = {
    'home': 'you', 'profile': 'you', 'audience': 'you', 'security': 'you', 'locked-area': 'you', 'my-data': 'you',
    'relationships': 'you', 'profile-card': 'you', 'credential-homes': 'you', 'services': 'you', 'keys': 'you', 'signup-credits': 'you', 'economy-achievements': 'you',
    'app': 'look', 'access': 'look', 'sound': 'look', 'voice-sounds': 'look', 'map': 'look',
    'assistant-voices': 'assist', 'voice-print': 'assist', 'assistant-modes': 'assist', 'memory': 'assist', 'watches': 'assist', 'tools': 'assist', 'assistant-keys': 'assist',
    'interfaces': 'screens', 'calendar-sync': 'screens', 'notifications': 'screens', 'notifier': 'screens',
    'household': 'share', 'sharing': 'share', 'join-approval': 'share', 'folders': 'share', 'own-sync': 'share', 'copies': 'share', 'post-copies': 'share',
    'posts': 'posts', 'open-profile': 'posts', 'sites': 'posts', 'toolkits': 'posts', 'articles': 'posts', 'outside': 'posts', 'mail': 'posts',
    'boxes': 'box', 'domains': 'box', 'runs-where': 'box', 'mesh-health': 'box', 'two-node-check': 'box', 'node-care': 'box', 'record-translation': 'box',
    'people': 'box', 'backups': 'box', 'reach': 'box', 'local_names': 'box', 'signing': 'box', 'exposed': 'box', 'box_controls': 'box', 'box_sound': 'box', 'private_network': 'box', 'my_devices': 'screens', 'zone': 'box', 'assistant_shared': 'box', 'agent': 'box', 'commands': 'box', 'lab': 'box',
};

export const SETTINGS_NAV = SETTINGS_MENU.map(([key, page, text, who]) => ({
    id: key,
    page,
    href: pageHref(page),
    label: pageById(page).label,
    labelKey: 'c_personal.' + text,
    hintKey: 'c_personal.' + text + '_hint',
    operator: who === 'operator',
    group: SETTINGS_GROUP_OF[key] ?? 'you',
}));

/** The settings items of each group, in the order of SETTINGS_MENU. */
export function settingsByGroup(items = SETTINGS_NAV) {
    return SETTINGS_GROUPS.map((g) => ({ ...g, items: items.filter((item) => item.group === g.id) })).filter((g) => g.items.length);
}

/** The tabs on the node pages. */
export const NODE_NAV = NODE_MENU.map(([key, page]) => ({
    key,
    page,
    href: pageHref(page),
    label: pageById(page).label,
    labelKey: 'c_node.nav.' + key,
}));

/** The host pages, with the group each one sits in. */
export const HOST_NAV = HOST_MENU.map(([key, page, group, label]) => ({
    key,
    page,
    href: pageHref(page),
    group,
    label,
    labelKey: 'c_host.nav.' + key,
}));

/** The screen bar: groups, each with its tabs. */
export const JARVIS_GROUPS = JARVIS_MENU.map(([key, tabs]) => ({
    key,
    tabs: tabs.map(([page, glyph]) => ({ id: page, href: pageHref(page), glyph, label: pageById(page).label, labelKey: pageById(page).labelKey })),
}));

/** The tiles on the workspace home page. */
export const WORKSPACE_TILES = TILE_MENU.map((page) => ({
    id: page,
    href: pageHref(page),
    label: pageById(page).label,
    labelKey: pageById(page).labelKey,
    icon: pageById(page).icon || 'arrow-right',
}));

/** Lane body-homes (W-0624): the kinds of the bodies menu, with the addresses read from the rows. */
export const BODY_NAV = BODY_MENU.map(([kind, page, joins, more, start]) => ({
    kind,
    page,
    href: pageHref(page),
    joins,
    moreHref: pageHref(more),
    startHref: start ? pageHref(start) : null,
}));

/** The address of the home page of one household or one organization. */
export function bodyHref(kind, id) {
    const body = BODY_NAV.find((b) => b.kind === kind);
    if (!body || !id) return null;
    return body.joins === 'query' ? body.href + '?id=' + encodeURIComponent(id) : body.href + '/' + encodeURIComponent(id);
}

/* ------------------------------------------------------------------ tour
   Tour-as-a-mode (operator-settled): entering any stop with ?step=N turns the
   mode on for the session; the bar follows the player to any stop, keeps
   their place on non-stops, and Exit ends it. This Phase-1 track walks the
   WIRED surfaces only — it grows every phase toward the mockups' 117-stop
   contract (the Phase-10a acceptance checklist). Stops must be reachable by
   any signed-in player (no role-gated pages). */
export const TOUR = [
    { act: 'Arrive', href: '/register', title: 'Create your account', blurb: 'A name and a way back in. Nothing here is asked to prove you deserve a vote. Living somewhere is the whole test.' },
    { act: 'Arrive', href: '/explore', title: 'Explore the world', blurb: 'Choose a place or civic role, then continue into community, work, or learning.' },
    { act: 'Arrive', href: '/workspace?part=community', title: 'Home', blurb: 'What’s happening now, and what’s yours to act on.' },
    { act: 'Arrive', href: '/civic/record', title: 'My record', blurb: 'Your civic life in one place: residency, votes cast (never how), and your public acts.' },
    { act: 'Arrive', href: '/journeys', title: 'Journeys', blurb: 'Learn by doing. Each journey walks one real process; finishing one goes on your profile.' },
    { act: 'Arrive', href: '/learn', title: 'Learn', blurb: 'Plain-language explanations of how any of this works. Reading costs nothing and unlocks nothing. Knowing is not a qualification.' },
    { act: 'Arrive', href: '/civic/residency', title: 'Say where you live', blurb: 'Living in a place is the only requirement for every right here.' },
    { act: 'Your place', href: '/jurisdictions', title: 'Places', blurb: 'Every place on Earth, planet to neighborhood. Each governs itself.' },
    { act: 'Your place', href: '/legislatures', title: 'Legislatures', blurb: 'Every chamber, sized by population. Seats follow people.' },
    { act: 'Speak & gather', href: '/civic/square', title: 'The public square', blurb: 'Open speech on the public record. No one can quietly remove it.' },
    { act: 'Speak & gather', href: '/civic/rooms', title: 'Messages', blurb: 'Direct and group messages: private, like a ballot.' },
    { act: 'Speak & gather', href: '/civic/petitions', title: 'Petitions', blurb: 'Gather signatures to put a question to everyone.' },
    { act: 'Speak & gather', href: '/civic/halls', title: 'The halls', blurb: 'Where a place talks to itself: threads bound to the bills, candidacies and petitions actually in front of it.' },
    { act: 'Speak & gather', href: '/civic/commons/square', title: 'A place’s commons: the square', blurb: 'The square scoped to one jurisdiction: the same open record, only about here.' },
    { act: 'Speak & gather', href: '/civic/commons/halls', title: 'A place’s commons: the halls', blurb: 'Testimony that can be sealed into the permanent record: speech that becomes evidence.' },
    { act: 'An election', href: '/elections', title: 'An election', blurb: 'The race, its phase, and the clock.' },
    { act: 'An election', href: '/elections/open-ballot', title: 'Open ballot', blurb: 'The approval phase: quietly approve the people you’d want on the ballot.' },
    { act: 'An election', href: '/elections/ranked-ballot', title: 'Ranked ballot', blurb: 'Rank your choices. Seats go out in fair shares, and no vote is wasted.' },
    { act: 'An election', href: '/elections/results', title: 'Results', blurb: 'The count, round by round. Watch votes move until every seat is filled.' },
    { act: 'An election', href: '/elections/candidacy', title: 'Stand for office', blurb: 'If you live there, you can run. That’s the whole requirement.' },
    { act: 'Organizations', href: '/organizations', title: 'Organizations', blurb: 'Parties, businesses, nonprofits: one open registry, no party machinery.' },
    { act: 'The courts', href: '/judiciary/docket', title: 'The docket', blurb: 'Every case is public record: panels of judges, juries of residents.' },
    { act: 'The record', href: '/system/public-records', title: 'Public records', blurb: 'The permanent public record. It cannot be quietly edited.' },
    { act: 'The record', href: '/system/audit-chain', title: 'The audit chain', blurb: 'Every act, hash-chained. Verify it yourself.' },
    { act: 'The record', href: '/system/amendments', title: 'Amendments', blurb: 'The constitution changes through exactly two doors, both in the open.' },
    { act: 'The record', href: '/system/clocks', title: 'The clocks', blurb: 'Every interval, deadline, and threshold that starts a process without anyone asking.' },
    { act: 'Help', href: '/support/report', title: 'Report an issue', blurb: 'A bug, a question, or something that needs review: file it here.' },
    /* Wave 2 pages (lanes 2/13/15) — appended, never inserted, so existing
       ?step=N links keep their positions. Only param-free landings that resolve
       on any world: record-detail pages (/economy/requests/{posting},
       /economy/agreements/{contract}, /people?who=) need a live record or eat
       ?step on redirect, so they are reached from their parents in-app, not
       here. Acts reuse earlier groups where they fit; the index consolidates. */
    { act: 'Your place', href: '/jurisdictions/bootstrap', title: 'How a place wakes up', blurb: 'The critical-population threshold and the seven-step activation that brings a place to life.' },
    { act: 'Your place', href: '/jurisdictions/union-formation', title: 'Union formation', blurb: 'How places join into one: by dual supermajority, with join and exit mirrored.' },
    { act: 'Your place', href: '/jurisdictions/disintermediation', title: 'Removing a middle layer', blurb: 'Constituents fold up one level and keep governing themselves.' },
    { act: 'Your place', href: '/jurisdictions/restoration', title: 'Rebuilding a lost government', blurb: 'The restoration cascade, legitimacy scoring, and the defense of a place brought back.' },
    { act: 'Between governments', href: '/federation', title: 'Between governments', blurb: 'Federation, borders settled by supermajority, and how instances stay one world.' },
    { act: 'The economy', href: '/economy/stipend', title: 'The civic stipend', blurb: 'A modest, unconditional share for taking part, paid to people, never to accounts.' },
    { act: 'The economy', href: '/economy/agreements', title: 'Agreements', blurb: 'Every contract has a floor of terms. Open one to see its signatures and the deal.' },
    { act: 'The record', href: '/achievements', title: 'Achievements', blurb: 'Civic firsts, guided journeys, and a place’s milestones, sealed to an append-only record.' },
    /* Wave 3 (A2 "stops toward 117") — appended, never inserted, so existing
       ?step=N links keep their positions. EXISTING, non-dead surfaces only:
       each renders for a signed-in player (auth-gated is fine — the tour is
       walked signed-in, exactly like /civic; the operator/* shells render for
       ANY authenticated user and show a sign-in-as-operator prompt inside, so
       they are demonstrable, not 403). Deliberately NOT here yet: the live-room
       / halls keystone (/civic/commons/*, /civic/halls) waits for lane 3; the
       two param targets (person profile /people?who=, work request
       /economy/requests/{posting}) stay parent-reached — no fixture guarantee
       of a stable handle/UUID, and a dead stop is worse than none; /setup
       refuses once a world is founded, so operator-setup is a dead stop and is
       omitted. The index groups by act; step numbers are global append-order. */
    { act: 'The economy', href: '/economy', title: 'The market', blurb: 'Your money, the open market, and public finance: the whole economy in one place.' },
    { act: 'The economy', href: '/economy/wallet', title: 'My wallet', blurb: 'What you hold and what has moved. Private to you, like a ballot.' },
    { act: 'The economy', href: '/economy/market', title: 'The open market', blurb: 'Offers and requests between people: a two-sided market, settled in the open.' },
    { act: 'The economy', href: '/economy/units', title: 'Units & money', blurb: 'What a unit is and how money is issued: abstract, with no payment rails.' },
    { act: 'The economy', href: '/economy/treasury', title: 'Public finance', blurb: 'A place’s treasury, in the open: what came in, what went out, and why.' },
    { act: 'The economy', href: '/economy/joint-ledgers', title: 'Joint ledgers', blurb: 'Shared accounts that move only when the people who share them agree.' },
    { act: 'Organizations', href: '/organizations/co-determination', title: 'Worker seats on the board', blurb: 'Past a threshold of employees, workers elect seats on the board, by the same fair count.' },
    { act: 'Organizations', href: '/organizations/transfers-conversions', title: 'Ownership changes', blurb: 'How an organization changes hands or converts type, with every step on the record.' },
    { act: 'Your place', href: '/civic/relocation', title: 'Move somewhere new', blurb: 'Change where you live and your rights follow you. Residency is the only key.' },
    { act: 'The record', href: '/system/term-sync', title: 'Terms end together', blurb: 'Why civil and judicial terms move in lockstep: ten years, synchronized.' },
    { act: 'The record', href: '/reach', title: 'Reach', blurb: 'How many have taken part: a gauge that measures, never a lever that rules.' },
    { act: 'Help', href: '/support/tickets', title: 'Your reports', blurb: 'Everything you’ve filed and where it went: a bug, a question, or a call for review.' },
    { act: 'Help', href: '/system/accessibility', title: 'Accessibility', blurb: 'What’s built in, what’s still coming, and how to tell us where it falls short.' },
    { act: 'Help', href: '/system/constitutional-questions', title: 'The hard questions', blurb: 'The design decisions people ask about most, answered against the Template.' },
    { act: 'Run a box', href: '/operator', title: 'Box overview', blurb: 'Review this box’s health and open its hosting controls.' },
    { act: 'Run a box', href: '/operator/dns', title: 'DNS & certificates', blurb: 'How a node is reached on the network, and how it proves it’s really itself.' },
    { act: 'Run a box', href: '/operator/moderation', title: 'Moderation & the legal floor', blurb: 'The only removals allowed: four narrow carve-outs, never a viewpoint.' },
    { act: 'Run a box', href: '/operator/roles', title: 'Who runs this box', blurb: 'The people trusted with the machine: a separate question from who holds office, and it confers none.' },
    { act: 'Run a box', href: '/operator/mesh', title: 'The mesh', blurb: 'Which other instances this one has met, and what it accepts from them.' },
    { act: 'Run a box', href: '/operator/identity', title: 'Identity & keys', blurb: 'How this node proves it is itself, and how it recognises its neighbours.' },
    { act: 'Run a box', href: '/operator/versioning', title: 'Versions & upgrades', blurb: 'What code this node is running. One world can span versions, so it has to be legible.' },
    { act: 'Run a box', href: '/operator/operations', title: 'Day-to-day operations', blurb: 'Backups, queues and the jobs that keep the clocks turning.' },
    { act: 'Run a box', href: '/operator/federation', title: 'Federation console', blurb: 'Peering, Full Faith & Credit, and which instance is authoritative for what.' },
    /* The live civic rooms. Work row W-1023 (the demo data boundary): this stop held the id of
       one demo meeting, a row that exists only on a box where the room demo was run. The stop
       now opens the list of live rooms, which reads the rooms of the box itself. The stop keeps
       its place and its words, so the tour text of every language stays right. */
    { act: 'Live rooms', href: '/rooms', title: 'A live committee hearing', blurb: 'A committee meets in the open. Anyone may watch, residents may testify, and every word goes on the permanent record. The chair runs the room; the system runs the bureaucracy.' },
];

/* The first-visit track — a stranger's short arc through the tour, a subset of
   TOUR named by href (the app stops carry no `rel`, so we key on href). The
   /tour index leads with these before the full grouped walkthrough. Only hrefs
   already present as TOUR stops resolve; the rest are skipped, so this list can
   name aspirational stops without breaking as surfaces wire (Slice 4). */
export const FIRST_VISIT = [
    '/workspace?part=community',
    '/civic/residency',
    '/jurisdictions',
    '/civic/square',
    '/civic/petitions',
    '/elections',
    '/elections/ranked-ballot',
    '/journeys',
    '/system/audit-chain',
    '/support/report',
];

/* The community walk (setup flow S8.6, W-0788): three short pages from the tour stops, named by
   href like FIRST_VISIT. The page starts from the person's own place. `journey` is the 'Go
   deeper' journey of the page (config/cga/journeys.php). Only hrefs present as TOUR stops show
   (composables/tourMode.js walkPages). tests/js/tourMode.test.mjs pins that every href is a stop. */
export const COMMUNITY_WALK = [
    { key: 'place', journey: 'become-a-resident', stops: ['/jurisdictions', '/legislatures', '/jurisdictions/bootstrap'] },
    { key: 'elections', journey: 'election', stops: ['/elections', '/elections/candidacy', '/elections/ranked-ballot', '/elections/results'] },
    { key: 'courts', journey: 'court-case', stops: ['/judiciary/docket', '/organizations', '/civic/petitions', '/economy/treasury'] },
];

/* -------------------------------------------------- the Learn drawer text
   Plain-language "what this screen is about", keyed by the surface module
   (config/cga/surfaces.php modules). Ported from mockups/v3 shell-v2.js
   LEARN_BY_MODULE.

   K-2 (2026-07-28): per-surface Learn copy now lives in the GENERATED
   registry/education.js (EDUCATION_BY_SURFACE — authored in
   docs/plans/education/K2_CONTENT_*.md, emitted by
   scripts/education/build_education_payload.mjs). The old LEARN_BY_SURFACE
   hand-synced copy is gone: all five of its entries moved into the authored
   corpus verbatim, so this module map is now purely the FALLBACK for pages
   with no authored entry. Three keys here — `federation`, `support`,
   `social` — match no surfaces.php module; they serve LearnFlyout's
   URL-segment fallback (e.g. /support/report) and are deliberate, not drift. */
export const LEARN_BY_MODULE = {
    civic: 'Your civic home: what’s happening now, and what’s yours to act on.',
    electoral: 'How elections work here: anyone who lives in a place can vote and stand for office. Approvals pick the ballot; ranking fills the seats in fair shares, so no vote is wasted.',
    legislature: 'How lawmaking works: bills are shaped in committee, debated on the floor, and every vote is counted against all serving seats, so absence never shrinks the bar.',
    executive: 'The executive is the doing arm: it carries out the laws and runs the departments, and it answers to the legislature that created it.',
    judiciary: 'How the courts work: panels of judges, advocates open to anyone, juries of residents, and rulings on the public record.',
    organizations: 'Organizations: parties, businesses, nonprofits, and common-good corporations share one open registry. Anyone, person or organization, can endorse any candidate.',
    jurisdictions: 'Places: every jurisdiction from a neighborhood to the planet: how they wake up, merge, split, and govern themselves.',
    operator: 'Running a node: the volunteer servers the world runs on. Keeping it online buys no vote and no seat.',
    system: 'The permanent public record, the clocks that drive the world, and how an instance is founded.',
    federation: 'Between governments: how instances discover each other, peer, and stay one world.',
    support: 'Getting help and reporting anything that’s wrong.',
    social: 'How the social layer works: the square, groups, and reaching people.',
    economy: 'Find work, exchange goods and services, and review agreements before consenting to them.',
    rooms: 'Browse public meetings by place, or open a room for an institution you serve in.',
    learn: 'Choose a lesson, guided journey, or video. Learning is open to everyone.',
};

/* Convenience: the tour entry href (stop 1 with the mode armed). */
export function tourStartHref() {
    return TOUR.length ? TOUR[0].href + (TOUR[0].href.includes('?') ? '&' : '?') + 'step=1' : '/';
}
