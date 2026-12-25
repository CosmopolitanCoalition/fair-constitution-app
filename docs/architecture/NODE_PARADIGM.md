# The node paradigm

State lines refreshed 2026-12-13 against the repository. Each "Built" statement names the file that proves it. Later rulings (2026-12-12 and 2026-12-13) are in the `_ANS` dict of `docs/plans/ui/tools/gen_app_rubric.py` and are summarized in section 12. The index of all documents is `docs/README.md`.

Status: design record, written 2026-11-02 from the operator's direction. Rulings of the same day are in section 9. The mesh, address, sharing and replication designs are in `NODE_MESH_AND_DATA_SHARING.drawio` (fourteen linked pages, merged from the former NODE_PARADIGM.drawio on 2026-11-03). The code is the authority on what is built (see CLAUDE.md). Every "Built" statement below was checked against the repository on 2026-11-02 unless a later date is given. Pages 1 (node types) and 4 (ways in) came from the former `NODE_PARADIGM.drawio`. Page 12 is the former "Mesh and addresses" page, kept as a second view of how nodes connect.

## 1. The idea

A node is a self-hosted instance that keeps a set of people, groups and their data organized. One node type serves one scale of life. The nodes share data with each other by consent, under permissions that the data owner sets. Privacy is the default. Nothing leaves a node unless its owner agreed and the receiving node is known.

## 2. The four node types

| Type | You use it to keep | Typical uses | Built today |
|---|---|---|---|
| Individual | yourself organized | calendar, tasks, contacts and CRM, inbox, messenger and calls, secret vault, API keys for tools | Yes. Added 2026-11-02. |
| Household | your close relationships organized | couples, polycules, single and multi family homes, parents together or apart, friends and social networks, people living alone | Yes, as a kit (2026-12-13). Every person starts in a household of one. Members, guests, invites, a named successor and shared files exist. Code: `app/Services/Household/Households.php`, `database/migrations/2026_12_13_120000_create_households.php`, page `resources/js/Pages/Personal/Household.vue`. |
| Organization | your cohorts organized | businesses and workplaces, private membership groups, charities and NGOs, governing bodies, schools | Partly. The organizations module (Phase 4) exists. Shared files and shared CRM do not. |
| Community | your communities organized | small and large communities, civic institutions, networks of communities, markets of goods and skills, self-governance tools | Yes. Almost all of Statecraft today is this type, in simulation. |

The type is a role, not a machine. One box can host any mix of types, many users, and many of each type. A person can hold an Individual node on the same box as their Household node and a community's node. Every person starts in a household of one.

## 3. Inside one instance

Every type on a box shares the same base:

- permission and consent layer: owner-only data, per-user keys, scoped API keys, the secret vault
- node identity: Ed25519 keys, signed requests between nodes
- data and queues: Postgres with PostGIS, Redis
- talk: Matrix for text, LiveKit for calls. One floating window holds the call and its chat.
- files and backup: local storage, with copies on peers the owner chooses
- sync layer: what this node shares with which other nodes

The Individual node is the base. Household, Organization and Community nodes add shared spaces on top of it.

## 4. Permissions and consent

These rules apply to every type.

1. A person chooses which boxes hold their data.
2. Shared assets and joint organizations may live on several boxes.
3. Nothing syncs without consent. The sending node signs every request.
4. A box that is not physically in a place may hold that place's data read-only.
5. A tool that acts for a person uses a key that person issued, with only the scopes they chose. Nothing is sent as the person without their approval.
6. Hosting a domain carries the community's agreement to that DNS entry. Every user on an agreeing domain is traceable, and nodes know which domains each other host.
7. A person opens data to individuals, to user-defined groups by membership, or to the community data of the places they occupy. Joining a community is the person's own act of consent. It is what unlocks the community's civic tools for them.

## 5. Addressing

Ruled 2026-11-03. Every node uses the DNS address system. The community tree is the DNS tree. A person is the text before the `@`. The chain of places is the text after it, read from the right. The mesh root is `worldofstatecraft.org`. Any other TLD can be aliased to the same mesh. Diagram: page 5 of `NODE_MESH_AND_DATA_SHARING.drawio`.

Forms in use now:

| Form | Meaning | Sample |
|---|---|---|
| `User@Organization(s).LocalityChain(s)` | a person on a household or organization box | `Alex@ARivers.mecklenburg.nc.usa.earth` |
| `User@LocalityChain(s)` | a person held by a community box | `Maria@mecklenburg.nc.usa.earth` |
| `User@OwnDomain` | a domain the holder owns, aliased into the mesh | `Alex@arivers.example` |
| `Organization(s)@LocalityChain(s)` | a group address | `acme@mecklenburg.nc.usa.earth` |
| `User+Unique+Alias@earth` | a generated id plus a chosen alias, unique in the mesh | `Alex+Unique+Alias@earth` |

Short forms drop the mesh root. The web profile uses a dot in place of the `@`. The same text works for mail and SIP. A person may belong to several households and organizations, and holds one name on each. A client reads the chain from the right and connects to the nearest box that offers the datastore. This lets the client choose where its data goes.

Recursive hosted inboxes (W-0508, built): a county, state, country, planet or the root may offer to be an inbox for people below it, written with a `+` chain (`Alex+ARivers+mecklenburg@nc.usa.earth`). The operator of the host switches the offer on. Each person accepts or declines each offer on `/settings/mail`. The host seals waiting mail to the person, and the box of the person collects it. Code: `app/Services/NodeMail/Hosted/`.

Places are a choice. The tree follows real places or a custom layout. Setup step 0 (cosmic address, Multiverse) already places a community in virtual space or on the real-world map.

Boxes do not need a type of their own. Individual, household and community kits can all run on one box. Every box joins a household, an organization or a community. Personal, household, organization and community credential stores follow one model: an owner, a scope, and consent to share.

The three DNS decisions were ruled on 2026-12-12. The answers are recorded in the rubric (`_ANS` in `docs/plans/ui/tools/gen_app_rubric.py`):

| Id | Question | Ruling |
|---|---|---|
| dns-name-shape | How a node's name maps onto the jurisdiction tree | A: as drawn on pages 5 and 6 of the mesh diagram. The community tree is the DNS tree. Each community box serves its own zone. The parent delegates to the child. |
| dns-foreign-domain-keys | How a domain holder lets chosen nodes host its domain | A: a domain and its certificate are an owned credential like any other, with an owner, grants, renewal and a use record. |
| dns-home-node-reach | How a home node behind a router reaches the mesh | B: every node can be a community node. A box that can be reached relays for boxes that cannot. |

A wildcard certificate covers one label. The demo uses hyphens for that reason (`demo-...`), not dots.

Built by 2026-12-13:

- Address forms are parsed, printed and stored per person, household and organization: `app/Support/AddressText.php`, `app/Services/Address/AddressBook.php`, `resources/js/lib/addressText.js`, migration `2026_12_18_150000_create_addresses_and_credential_assets.php`.
- A signed "where to reach me" document is served at `/.well-known/cga-reach`: `app/Services/Node/ReachDocument.php`, route in `routes/web.php`. The node's tree name is a column on `instance_settings` (migration `2026_12_17_150000_instance_settings_tree_name.php`).
- Zone data for the node's own name, with a child's delegation when its join request is approved: `app/Services/Node/ZoneData.php`, `app/Console/Commands/NodeZoneExportCommand.php`, page `resources/js/Pages/Node/Zone.vue`.
- A relay plan between two linked nodes: `app/Services/Node/RelayPlan.php`, `app/Console/Commands/NodeRelayConfigCommand.php`.

A name server on the box: `app/Services/Node/ZoneAnswers.php` answers DNS questions about the zone of the box, and `php artisan node:zone-serve` listens over UDP and TCP (the `names` part of `docker-compose.yml`, off until the operator starts it). An operator can also give the exported zone file to another name server. Tests: `tests/Feature/ZoneNameServerTest.php`. No relay has carried public traffic (work row W-0499).

## 6. Ways in

Any screen can drive a node. Phones, desktops, laptops and TVs use the installed web app or a native app where one exists. A smart speaker is voice only. The Jarvis voice satellite turns a spoken request into a command for the node and can pick which screen shows the answer.

Built today: the installed web app (manifest and service worker in `public/`), the sign-in session, per-user API keys. Built by 2026-12-13: device pairing by a short code (`database/migrations/2026_12_17_120000_create_device_pairings.php`, page `resources/js/Pages/Personal/Interfaces.vue`, routes `/settings/interfaces` and `/pair` in `routes/web.php`), a pairing client for the voice satellite (`voice-assistant/statecraft_voice/pair.py`), and display pages for a shared screen (`resources/js/Pages/Personal/DisplayHome.vue`, `DisplayPicker.vue`, `DisplayGuest.vue`). Not built: native apps. No real device has been paired (work row W-0532).

## 7. What Setup does today and what it needs

Today the wizard walks: bootstrap (migrate, founder account), the solo or join fork (`instance_settings.setup_mode`), operator profile, then steps 0 to 6. Steps 0 to 6 build a Community node: cosmic address, constants, map data, districts, scale up, simulate, confirm. Nothing asks what the box should host.

Ruling (2026-11-02): no new front door for a fresh node is built now. The work targets the running development instance: interfaces to manage a node in progress, starting with a node profile in the operator area.

Needed, in order (state on 2026-12-13 in brackets):

1. A node profile in the operator area. It shows and changes which node types this host runs. Individual is always on. Community is a switch (simulation, or a real community). [Built: `app/Http/Controllers/Operator/NodeProfileController.php` at `/operator/node`, `app/Services/Node/NodeProfileService.php`, `app/Services/Node/NodeKits.php` as the one owner of "is this kit on", `app/Support/CommunityMode.php`.]
2. A scope per type: who may hold an account here, which places or groups the data covers, and what is shared outward. The vocabulary is open (rubric `node-scope-vocabulary`).
3. Resources per type: storage and compute this host offers the mesh, and how a community node sets its allotments and replication target (designs: `NODE_MESH_AND_DATA_SHARING.drawio`, pages 9 and 10).
4. A measured list of the containers each node set needs (section 10). [Built: `app/Services/Node/NodeMeasure.php`.]
5. An interfaces area: install the web app, issue API keys, pair a voice satellite. [Built: `resources/js/Pages/Personal/Interfaces.vue`.]
6. An address area, after the DNS decisions are ruled. [Built in part: `resources/js/Pages/Personal/Domains.vue`, `resources/js/Pages/Node/Zone.vue`.]

The full fresh-node front door is a later job. It will assume the data model above.

Storage: one JSON column on `instance_settings` for the hosted types and their scopes. The columns are `hosted_node_types` and `node_scopes`. Created by `database/migrations/2026_11_04_100000_instance_settings_node_profile.php`.

## 8. Open decisions

Ruled: `node-types-default` and `node-scope-vocabulary` (section 9), and the three DNS questions (section 5, 2026-12-12). Mail server (`node-mail-server`, 2026-12-12): no product is chosen now. The requirement is that mail servers on different nodes sync with each other. Questions that are still open are in the Questions tab of the rubric.

## 9. Rulings of 2026-11-02

- The Individual node is the default. Every person is in a household, and a household of one is the starting case.
- The tools built in the Jarvis prototype are the Individual node's features. They are brought into this application and added to the default user profile.
- World of Statecraft becomes the simulation Community node, an optional add-on. A real community node is the other choice. Either can connect to another node and sync.
- This instance stays a running development instance of the game. Its demo data and maps stay as they are. The map setup and re-import steps are retired. A public deployment starts from scratch with a household node and no demo data.
- The running demo box keeps a backup copy on a second box that hosts the Individual node only.
- The constitutional engine is not a concern for this work.
- Email: use an established mail server and place it on the node's domain tree. Do not write mail transport from scratch. Calendar, CRM, tasks and projects are native tables.
- Pipeline view and builder: held until the second machine has it working.
- Dashboards do not replace the second machine's. That machine's individual node gains web apps that the Statecraft interfaces control. The Statecraft interfaces are the ones the assistant drives. The Statecraft screens are simplified as features arrive, for TV and voice use.
- Scope and roles: free-form rules inside four contexts (individual, household, organization, community), built on the civic roles. The system roles (R-xx) are reused for organizational roles. Individual and relationship roles are added on top, with user-defined labels such as a CRM label (friend, family, coworker).
- Onboarding a person: the node operator onboards each person by the relationship the operator defines, for example by an invite sent over an external channel.
- A household is an organization type. An organization is an organization, so the civic roles extend to households. A household manages permission delegation by presets it chooses, and names triggers for succession (a custom ruleset, or a larger organization toolkit for a family that runs as a business).
- A community node maps up to a top-level domain or subdomain that offers a community mesh. The operator adopts that mesh, self-signs, or simulates. The operator then runs the build-from-scratch engine or a prebuilt option (like this instance), and connects with their own network equipment, a cloud tunnel, or stays LAN-only behind their own VPN.
- Joining a community is the owner's consent. It unlocks the person's civic tools there: founding or joining organizations, and the marketplace. Elections run on the existing engine.
- Mail server: held until the three DNS questions are ruled.
- Next build: the backup outline, `docs/operations/BACKUP_DEFIANT_TO_VOYAGER.md`.
- Direction of work: features move from the second machine into this application. Surfaces move from this application to the second machine's TV-controllable interface. The last interface is the next demo.

## 10. Containers by node set

The compose files define these services. Which ones each node set truly needs is not measured yet.

| Set | Services | Source |
|---|---|---|
| Base | nginx, app, postgres, redis, scheduler, horizon | `docker-compose.yml` |
| Talk | matrix, mas, livekit (profile `voice`) | `docker-compose.yml` |
| Community simulation | etl (map ingestion, finished here), redis_queue, horizon at its large memory setting | `docker-compose.yml` |
| Dev only | vite (profile `dev`) | `docker-compose.yml` |
| Private network | meeting (Headscale), private-net and private-net-pass, entry-pass and entry-way (profiles `meeting`, `private-net` and `entry`, W-1112) | `docker-compose.yml` |
| Mesh options | caddy (public overlay), headscale (tailnet, by hand), patroni with etcd and haproxy (data-tier failover) | `docker-compose.public.yml`, `.headscale.yml`, `.ha.yml` |

A box can run one set or all of them. The running demo box runs every set. Measure on it before cutting a service.

The measurement is built (W-0514). `php artisan node:measure` stores what each service uses. `scripts/node-measure-host.sh` adds the containers the app cannot read. The node health page shows the last result per kit. The table above still holds no measured numbers. Work row W-0514 records a first run on the demo box. The containers the app cannot read need `scripts/node-measure-host.sh` on the host.

## 11. Data privacy and replication (designs)

Designs: see `NODE_MESH_AND_DATA_SHARING.drawio`. Built in part by 2026-12-13, on one node only. No request, grant or data has crossed two real nodes (work rows W-0503, W-0528).

- Request and approve links (join a community, a household, an organization or one person): `app/Services/Links/JoinLinks.php`, migration `2026_12_17_170000_create_join_requests_and_peer_links.php`. `JoinLinks::allows()` is the hook for later data movement.
- Consent ledger, append-only, signed and chained: `app/Services/Consent/ConsentLedger.php`, migration `2026_12_18_110000_create_consent_ledger.php`.
- Who sees one item (the rings of page 8): `app/Services/Sharing/Audience.php`, migration `2026_12_18_100000_create_item_audiences.php`.
- Volunteered resources: `app/Services/Node/ResourceOffers.php`. Replication records: `app/Services/Replication/`.
- What runs on this node and bounded reads from a linked node: `app/Services/Node/NodeCapability.php`, `app/Services/Node/RemoteRead.php`.
- Posts with a scope chosen by the author: `app/Services/Feed/`, migration `2026_12_18_140000_create_feed_posts.php`.

The pages of the diagram:

- Page 1, node types: the four types as circles with the uses each serves.
- Page 2, clients and the open mesh: the community tree as the DNS tree, boxes with their screens and addresses.
- Page 3, inside a box: node kits and shared layers on one box, with the containers by kit.
- Page 4, ways in: every screen drives the same node through one surface layer.
- Page 5, address forms.
- Page 6, naming and internet protocols: one name serves DNS, HTTPS, SMTP, IMAP, SIP, Matrix, TURN, RTMP, CalDAV and WebFinger on the box. Profiles (personal, organization, community) link to outside services and public lines through a profile card, and contacts exchange handles by shared network kinds with per-field consent. Home boxes need a relay or smarthost for port 25 and NAT.
- Page 7, peer circles and the short path: households and organizations link directly and form their own community, independent of any physical community box. Data takes the shortest path (same network, direct, relay, tree) and stays on the member boxes. A link is a pair of signed grants in the consent ledger.
- Page 8, who sees what: rings from Me to the public, and a table of data classes against audiences. Everything outside Me starts at None. A person raises it per item and per audience.
- Page 9, self-selecting replication: the owner chooses what is copied, how many copies, and which hosts. Hosts volunteer capacity. A host stores ciphertext it cannot read. A signed consent ledger records every offer and grant. A community node sets a replication target for community records, a quota per member, and roles for nodes with more storage or compute.
- Page 10, settings screen mockup: what this node offers, what is held elsewhere, what it holds for others, community allotments, and the relationships in plain words, generated from the ledger.
- Page 11, off-network profile links: a catalogue of what can be linked (messaging apps, social networks, professional, media, meetings, phone and mail, web, payments, organizations, identity proofs), the link record, sharing between two people, publishing to a profile by audience, three ways to prove a link, and the rules (a link is a pointer, phone-number links default to private, removal cannot recall what was seen).
- Page 12, nodes one person may belong to: a high-level view of how nodes connect, with sample names in a delegated-subzone tree and the boxes that host them.
- Page 13, onboarding flow: nine steps for a node operator (who the box is for, where it lives, how it is reached, who is on it, what it offers, which tools to bundle, which AI assistants help, review, install and check). Box size picks the defaults.
- Page 14, bundled tools and AI assistants: native tools, self-hosted bundles (home and devices, monitoring, automation, media, AI brains, voice, office, files, notifications), pipelines that join devices and people through one permission layer, and proposed AI-assisted roles with a human sponsor.
- Page 15, the personal assistant (operator ruling 2026-11-03): the assistant is always the user's own and can do only what the user may do now. Permissions are checked at run time with the same system as the user's screens. Role toolkits follow the user's current roles: when a term ends and is not continued, the toolkit is gone on the next call. Personal memory belongs to the user, stays after a role ends and never reopens lost access. The compute comes from a key the user picks: self-hosted, personal cloud, or a community-issued key. A key lends compute only. The operator's key can offer the assistant right after account creation, even in the from-scratch flow. Surfaces are the app chat with browser speech to text and voice capture, the TV, speakers and satellites, and phone channels, each documented as its module is built. Ruled the same day: the assistant's read, quote and write rights on each datastore follow the user's civic role and the owner's post-relationship data-handling policy, set by community representatives and nodes for community data and by households when they establish shared ownership. Shared compute runs through an interface per household, organization and community. Keys propagate as subkeys that relay to models through the issuer's internal keys, node operators share their key layer securely, and the quota belongs to each subkey relationship. This answers the page 14 question about civic roles: the assistant holds no role of its own and takes its toolkit from the user.

Built today and reusable: node identity and signed requests between nodes, a certificate broker for peers, a Headscale tailnet test, Patroni data-tier failover.

## 12. Rulings after 2026-11-02

The full text and the operator's words are in the `_ANS` dict of `docs/plans/ui/tools/gen_app_rubric.py`.

2026-12-12:

- Anybody can create their own node. A node asks to join a community mesh, a household, an organization or one person's mesh. The operators or owners of that side approve it (`node-registration-default`).
- Every node can be a community node. A family box and a community box can be the same box. Hosting a community is optional. Seeing communities that other nodes host is part of every node (`community-kit-off-menu`, `dns-home-node-reach`).
- No second factor is required at this stage (`second-factor-scope`).
- Domains and certificates are owned credentials with renewal (`dns-foreign-domain-keys`). The credential model is in `PACKAGES_AND_CREDENTIALS.md`.
- A household is an informal organization and is private by default (`household-as-organization`, `household-visibility`).

2026-12-13 (keys `gp-*`):

- One interface and the assistant come first. The second-node proof follows (`gp-order`).
- The map data on the demo box is real and stays (`gp-sim-data`).
- Every node starts with every part. The community part may be dormant on small hardware (`gp-small-node`).
- A new node is approved first by the body it joins. The owners can change that setting (`gp-handshake`).
- Pages that do the same job are merged (`gp-merge-pages`).
- Every document points to the latest one. Old documents are archived in date order and are not deleted (`gp-instructions-file`).
