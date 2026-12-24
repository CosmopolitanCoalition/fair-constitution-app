# Packages for a node, and credentials as owned assets (2026-12-09)

Index of all documents: `docs/README.md`.

## Packages

| Need | Choice | State |
|---|---|---|
| Home devices | Home Assistant | guided setup built |
| Monitoring | Zabbix | guided setup built |
| Outside access | Cloudflare (token, tunnel) | guided setup built |
| Media player and previews | in-house (Kodi is not used) | player and preview tool built |
| Mail | Stalwart proposed. Postfix with Dovecot for people who want each part separate | operator to choose in the rubric |

Mail notes. Postfix with Dovecot is still the usual set of parts, and Mailcow is the common full bundle. Mailcow needs about 4 GB of memory by itself.
Stalwart is one program with SMTP, IMAP, JMAP and spam filtering, and is much smaller. It is younger, and some features are paid.
A home connection often cannot send mail directly, so a relay is likely needed whichever is chosen.
Comparison read: https://ahasend.com/blog/choosing-self-hosted-mail-server-2026-ten-complete-servers-compared

## Credentials as assets (design, not built)

Today a stored secret belongs to one person (`user_secrets`).

```mermaid
flowchart LR
  Owner[Owner: person, organization or community] --> C[Credential]
  C --> G[Grant: who, which use, until when]
  G --> Use[Node uses it for the grantee]
  Use --> Log[Entry the owner can read]
```

- A credential has one owner: a person, an organization or a community.
- Others get a grant to use it, not to read it. The node makes the call for them.
- A grant names the use, has an end date and can be withdrawn.
- For an organization or community, giving a grant follows that body's own rules (a role, or a vote).
- Every use is written to a log the owner can read.
- To decide before building: how the key that opens an organization's credential is held when its officers change, and what happens when a credential must be used on another node.

## Ruling 2026-12-12: one credential paradigm for every connection

This applies to every connection built from now on. No connection gets its own storage or its own sharing rules.

- **Account level, not box level.** A person connects an outside service to their Statecraft account. The connection follows the account to any node they sign in to.
- **Longest lawful life.** Use the provider's own single sign-on or OAuth where one exists. Keep the connection for the longest time the provider allows (refresh tokens, long-lived keys), and renew it before it expires. A pasted API key is the fallback.
- **The provider's terms stay between the person and the provider.** The app does not govern the outside account. It governs how the stored credential is used inside the mesh.
- **Per-credential control by the owner.** For each credential the owner sets who may use it, for what, and until when, including "act on my behalf". The owner defaults to the person who entered it.
- **Sharing and transfer.** An owner can share a credential with family or another body, or transfer ownership. Ownership can pass to a household, organization or community. Think of object ownership with explicit access entries, as in directory services. A grant lets the node use the credential for the grantee. It never reveals the secret.
- **Two separate layers.** (1) The security of the stored secret: encrypted in the vault, opened only at the moment of a call. (2) The wiring: one adapter per provider that follows that provider's own login and API changes. Updating an adapter never touches ownership or grants.
- **Reference model.** n8n's credential handling (encrypted at rest, a credential is a reusable object, shared per workflow or project). To read before the build.
- **No credentials in git.** Only code is committed.

Build order: the owner/grant tables and vault first, then each provider adapter on top. Microsoft is the first adapter.

## Rulings 2026-12-12 (second set)

- Key custody: the node holds the keys (rubric `credential-key-custody`, option A).
- A community is a type of organization. The standing government of a community is the organization that holds and delegates its authority. A community-owned credential is therefore an organization-owned credential, managed and granted through that organization.
- Sign-in: authenticator app codes and passkeys are both wanted. A person connects outside accounts for single sign-on and for other uses. Registration through single sign-on is wanted.
- Onboarding: ask for the address and validate it. Validation uses an operator-owned key to an outside service. Where the operator has no such key, no validation runs.

## Built 2026-12-12

- Owner, grants, transfer, use log, envelope encryption: `app/Support/CredentialVault.php`, `app/Services/Credentials/CredentialAccess.php`.
- Second factor (authenticator app, recovery codes): `app/Services/Auth/TwoFactor.php`, `app/Support/Totp.php`.
- Outside-provider sign-in, registration and account linking (any OpenID Connect provider): `app/Services/Auth/OidcClient.php`, `app/Http/Controllers/Auth/ExternalSignInController.php`. The provider's client secret is an owned credential.
- Screens: `/connections` (Sharing panel), `/connections/security`, `/login/verify`.
- Passkeys (register, sign in, complete the code page): `app/Services/Auth/Passkeys.php`, `resources/js/lib/passkeys.js`.
- Operator's one-use password link: `app/Http/Controllers/Auth/ResetLinkController.php`.
- Signed-in sessions list and sign-out: `app/Services/Auth/SessionRegistry.php`, `app/Http/Middleware/TrackSignedInSession.php`.
- Address entry at onboarding through the operator's `geocoder` connection: `app/Services/Integrations/AddressLookup.php`.
- Outside account by OAuth 2 (Microsoft, Google), tokens as an owned credential of kind `oauth`, renewed by the node: `app/Services/Integrations/OAuthAccounts.php`.
- Calendar and contacts copied from the connected account, by button and every half hour (`accounts:sync`): `app/Services/Integrations/AccountSync.php`.
- Open: household organization type (rubric question `household-visibility`), sync of an owner key to other nodes, mail from a connected account, write access at the provider, a guided setup for the Microsoft app registration.

## Connector templates (built 2026-12-12)

- The repository is `resources/connectors/*.json`, one file per outside service. A file gives the address, how the credential is presented (`oauth`, or `auth.type` of `bearer`, `header`, `basic`, `query`, `path`, `login`, `client_credentials`), a test call (`ping`), and named calls (`actions`). `{field}` and `{field|default}` are filled from the person's saved settings. Loader and generic client: `app/Services/Integrations/ConnectorTemplates.php`.
- Adding a service is adding a file. The test `ConnectorTemplatesTest::test_every_template_file_is_well_formed` checks every file.
- A person may connect several accounts of one service. The key is `service` or `service.slot` (24 characters at most).
- The addresses and scopes in the files were written from each provider's public documentation as known to the desk. No file has been proven against the live provider yet. Each proof needs the operator's app registration.
- Not covered by a template: SSH, IMAP and SMTP. They are not web calls. The vault stores those credential kinds; nothing uses them yet.

## Direction 2026-12-12: send a room out as a live stream

- Operator: a person connects their streaming accounts and sends a room out to them. Where the platform has its own restream (Restream, YouTube, Twitch, Facebook), the room is sent there. Otherwise the person gets an address to rebroadcast from: the node that hosts the room, or another node that acts as a restream node across the mesh.
- The node is to carry the protocols itself (WebRTC, RTMP), the same way it is to carry the mail protocols itself.
- Built so far: the `stream` block and the stream-key actions on the YouTube, Twitch, Restream and Facebook templates, and the `rtmp` template for any other target. Not built: the sender from a room to RTMP, RTMP ingest on a node, the restream-node role.

## Direct device connectors (built 2026-12-12)

- A device is a connector template in the group `devices`. Built: Sonos, generic UPnP renderer, Roku, WLED, Shelly, Tasmota, Philips Hue, Kodi, Yamaha MusicCast, Denon and Marantz, LG webOS.
- A template action may carry a `role` (`ConnectorTemplates::ROLES`), a `json` shape, or a `soap` envelope. `tls: "lan"` accepts a device's own certificate. `ping_action` names the action that proves the connection. `protocol: "ssap"` sends the calls over a socket (`SsapDevice`, `App\Support\WebSocketLite`).
- Spoken control: `VoiceCommands::things()` finds the person's device by the name they gave it and runs the action with the asked role (`DeviceActions`). Home Assistant stays as one more way to reach a device.
- No file has been proven against a real device. Finding devices on the network (SSDP, mDNS) and power-on by network packet cannot run from the app container. They need a helper on the host.

## Room broadcasts (built 2026-12-12)

A person in a live call sends the room out. Code: `app/Services/Broadcast`, `resources/js/lib/roomBroadcast.js`, `docker/mediamtx`.

- **Stream server.** MediaMTX runs as compose service `mediamtx`, profile `broadcast`. It needs `STREAM_SERVER_SECRET` in `.env`. Start: `docker compose --profile broadcast up -d mediamtx`.
- **Path of a broadcast.** The browser draws the call onto one canvas, mixes the sound, records it, and posts one-second pieces to `POST /broadcasts/{id}/chunk`. The app writes each piece into a named pipe in `storage/app/broadcast`. The loop `docker/mediamtx/carry.sh` runs one ffmpeg a broadcast: it reads the pipe, encodes H.264 and AAC once, and sends to every chosen address and to the node path `out/{id}`.
- **No new router port.** The browser uses ordinary HTTPS, so a node behind a tunnel works.
- **Accounts.** A connector template with `stream.resolve` is a place to send to. `key: secret` uses the saved key. `steps` call the service for the address. Stream-key templates: `youtube_key`, `twitch_key`, `facebook_key`, `rtmp`. Sign-in templates: `youtube`, `twitch`, `restream`, `facebook`. A step with `token` is sent with a token an earlier step returned.
- **Facebook Pages.** The `facebook` template has a `page_id` field. The person signs in, runs 'Pages I manage', and saves the ID of one Page. At start the node reads that Page's token and creates a live video on it. The sign-in asks for `publish_video`. The two calls that carry the Page's token are marked `internal`: the card does not list them and `run` answers 404. Not yet proven against Facebook.
- **Watching on the node.** `/live/{id}` plays HLS from `/broadcast/hls/out/{id}/index.m3u8`.
- **Another tool or node as the source.** A broadcast with `source: push` gives a token. The tool sends RTMP to `live/{id}?token=...` on port 1935. The same fan-out applies. This is the repeater role. The page `/broadcasts/send` (linked from Connected accounts) starts one, shows the server address and the stream key once, and lists the person's running and recent broadcasts with an end button (`GET /broadcasts/mine`).
- **A co-host on another box (W-0545).** The room is on the box of the host. A person of a connected box opens `/broadcasts/rooms`, pastes the address of the room and asks (`POST /broadcasts/cohosts`). The asking box sends the question signed to `POST /api/federation/cohost`. The host allows or refuses in the room panel; the public square and halls have no host and answer yes at once; rooms of institutions, organizations and cases take no question. After the yes the room opens at `/broadcasts/rooms/{id}` on the asking box, with a two-minute pass for the call from the box of the room. A start on the asking box asks the box of the room first, then the browser of the co-host sends the picture to the own box, and that box sends it to the co-host's own accounts. No key, address or account name crosses. The box of the room lists the co-host as live. The co-host, the host and the owner of the box of the room can end it; an end by the host is a refusal that holds until the host allows again. The asking box renews a lease each minute (`Cohosts::tick`) and ends the broadcast when the lease ends with no answer. A refusal takes the person out of the call. Code: `app/Services/Broadcast/Cohosts.php`, table `room_cohosts`. Proof: `tests/Feature/CohostTwoBoxTest.php`.
- **Who decides.** The stream server asks the app before each publish and read (`POST /internal/broadcast/auth`). It asks which broadcasts to carry every two seconds (`GET /internal/broadcast/jobs`).
- **Keys.** Send addresses hold stream keys. They are stored sealed in `room_broadcasts.sealed_addresses` and cleared when the broadcast ends. No page receives them.
- **Picture size.** Derived from the host's processor count: 480, 720 or 1080 lines. `STREAM_SERVER_QUALITY` overrides it.
- **Limit.** Named pipes on a bind mount need a Linux host.
